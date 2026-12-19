<?php

namespace App\Locations;

use App\Billing\ModuleAccess;
use App\Models\LocationMove;
use App\Models\LocationMovement;
use App\Models\LocationStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Models\WarehouseStock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saldo per lokasi rak. Lihat docs/LOKASI-RAK.md.
 *
 * Lokasi adalah rincian di bawah saldo gudang: jumlah semua lokasi satu
 * barang di satu gudang tidak pernah melebihi saldo gudangnya, dan sisanya
 * disebut "belum ditempatkan" (baru diterima, retur, hasil produksi, kiriman
 * antar gudang). Karena itu semua dokumen lama tetap berjalan tanpa memilih
 * lokasi: barang masuk tanpa lokasi menunggu putaway, barang keluar tanpa
 * lokasi dipotong dari lokasi menurut urutan ambil (sama dengan saran di
 * packing list), lalu dari yang belum ditempatkan.
 *
 * Semua penulisan saldo lokasi lewat kelas ini, di dalam transaksi
 * StockService::move (sesudah baris barang dan gudang dikunci) atau
 * relocate() (putaway/pindah lokasi, saldo gudang tidak berubah).
 */
class LocationLedger
{
    public const STRATEGY_FEWEST = 'fewest';

    public const STRATEGY_SEQUENCE = 'sequence';

    public const STRATEGY_MOST = 'most';

    /** Modul Lokasi Rak terbuka untuk tenant aktif. */
    public function enabled(): bool
    {
        return ModuleAccess::active(ModuleAccess::LOCATIONS);
    }

    public static function strategy(): string
    {
        $value = (string) module_setting('locations.pick_strategy');

        return in_array($value, [self::STRATEGY_FEWEST, self::STRATEGY_SEQUENCE, self::STRATEGY_MOST], true)
            ? $value
            : self::STRATEGY_FEWEST;
    }

    /**
     * Ikuti satu mutasi stok gudang ke saldo lokasi. Dipanggil dari
     * StockService::move di dalam transaksinya.
     *
     * @param  int  $warehouseBalance  saldo gudang (bucket ini) sesudah mutasi
     * @param  bool  $strict  barang keluar dari lokasi tertentu harus ada di sana;
     *                        bila tidak ketat, kekurangannya diambil dari lokasi lain
     */
    public function afterMove(
        Product $product,
        int $warehouseId,
        string $bucket,
        string $type,
        int $quantity,
        int $warehouseBalance,
        ?int $locationId,
        Model $reference,
        string $description,
        bool $strict = true,
    ): void {
        if (! $this->enabled()) {
            return;
        }

        $column = self::column($bucket);
        $rows = $this->lockedRows($product->id, $warehouseId);

        // Jalur cepat: barang ini belum pernah ditempatkan di gudang ini.
        if ($rows->isEmpty() && $locationId === null) {
            return;
        }

        $deltas = [];
        $placed = (int) $rows->sum($column);

        if ($type === 'in') {
            if ($locationId !== null) {
                $this->assertLocation($locationId, $warehouseId, true);
                $deltas[$locationId] = $quantity;
            }
        } else {
            $need = $quantity;

            if ($locationId !== null) {
                $here = (int) ($rows->get($locationId)?->{$column} ?? 0);

                if ($strict && $here < $quantity) {
                    $code = WarehouseLocation::query()->whereKey($locationId)->value('code');

                    throw ValidationException::withMessages([
                        'items' => "Stok {$product->name} di lokasi {$code} tinggal {$here} {$product->unit}.",
                    ]);
                }

                $take = min($here, $need);

                if ($take > 0) {
                    $deltas[$locationId] = -$take;
                    $need -= $take;
                }
            }

            // Sisanya dari lokasi menurut urutan ambil; yang masih kurang
            // dianggap diambil dari barang yang belum ditempatkan.
            foreach ($this->pickOrder($rows, $column) as $row) {
                if ($need <= 0) {
                    break;
                }

                $available = (int) $row->{$column} + ($deltas[$row->location_id] ?? 0);
                $take = min($available, $need);

                if ($take > 0) {
                    $deltas[$row->location_id] = ($deltas[$row->location_id] ?? 0) - $take;
                    $need -= $take;
                }
            }

            // Bila yang belum ditempatkan tidak cukup menampung sisanya, sisa
            // itu memang diambil dari rak (sudah tertangani di atas). Bila
            // lokasi masih memuat lebih dari saldo gudang, dirapikan di bawah.
        }

        $placedAfter = $placed + array_sum($deltas);

        // Penjaga: lokasi tidak boleh memuat lebih dari saldo gudang (mis.
        // modul sempat dimatikan sementara barang tetap keluar). Kelebihannya
        // dipotong dari lokasi dengan urutan terbalik.
        if ($placedAfter > $warehouseBalance) {
            $excess = $placedAfter - $warehouseBalance;

            foreach ($this->pickOrder($rows, $column)->reverse() as $row) {
                if ($excess <= 0) {
                    break;
                }

                $available = (int) $row->{$column} + ($deltas[$row->location_id] ?? 0);
                $take = min($available, $excess);

                if ($take > 0) {
                    $deltas[$row->location_id] = ($deltas[$row->location_id] ?? 0) - $take;
                    $excess -= $take;
                }
            }
        }

        $this->apply($product->id, $warehouseId, $bucket, $rows, $deltas, $reference, $description);
    }

    /**
     * Proses dokumen putaway / pindah lokasi: unit pindah dari lokasi asal
     * (kosong = belum ditempatkan) ke lokasi tujuan (kosong = keluarkan dari
     * rak). Saldo gudang tidak berubah.
     */
    public function relocate(LocationMove $move): void
    {
        $move->loadMissing('items.product', 'items.fromLocation', 'items.toLocation');
        $warehouseId = (int) $move->warehouse_id;

        DB::transaction(function () use ($move, $warehouseId) {
            foreach ($move->items->sortBy('product_id') as $item) {
                $product = Product::lockForUpdate()->findOrFail($item->product_id);

                if ($product->isBundle()) {
                    throw ValidationException::withMessages([
                        'items' => "{$product->sku} adalah paket bundling dan tidak punya stok sendiri.",
                    ]);
                }

                $column = self::column($item->bucket);
                $from = $item->from_location_id ? (int) $item->from_location_id : null;
                $to = $item->to_location_id ? (int) $item->to_location_id : null;

                if ($from === $to) {
                    throw ValidationException::withMessages(['items' => "Lokasi asal dan tujuan {$product->name} sama."]);
                }

                if ($to !== null) {
                    $this->assertLocation($to, $warehouseId, true);
                }

                if ($from !== null) {
                    $this->assertLocation($from, $warehouseId, false);
                }

                // Kunci saldo gudang supaya "belum ditempatkan" tidak dihitung
                // dari angka yang sedang diubah transaksi lain.
                WarehouseStock::query()->lockForUpdate()->where('product_id', $product->id)->get();
                $rows = $this->lockedRows($product->id, $warehouseId);

                $available = $from === null
                    ? $this->warehouseBalance($product, $warehouseId, $item->bucket) - (int) $rows->sum($column)
                    : (int) ($rows->get($from)?->{$column} ?? 0);

                if ($item->quantity > $available) {
                    $where = $from === null ? 'yang belum ditempatkan' : 'di '.$item->fromLocation?->code;

                    throw ValidationException::withMessages([
                        'items' => "Stok {$product->name} {$where} tinggal ".max(0, $available)." {$product->unit}.",
                    ]);
                }

                $deltas = [];

                if ($from !== null) {
                    $deltas[$from] = -$item->quantity;
                }

                if ($to !== null) {
                    $deltas[$to] = $item->quantity;
                }

                $this->apply($product->id, $warehouseId, $item->bucket, $rows, $deltas, $move,
                    $move->kind === LocationMove::KIND_PUTAWAY ? "Putaway {$move->code}" : "Pindah lokasi {$move->code}");
            }
        });
    }

    /**
     * Saran lokasi ambil untuk sekumpulan kebutuhan di satu gudang, dengan
     * urutan yang sama seperti pemotongan stok saat barang keluar.
     *
     * @param  array<int, int>  $needs  product_id => unit
     * @return array<int, array{locations: list<array{id: int, code: string, quantity: int}>, unplaced: int, short: int}>
     */
    public function suggest(int $warehouseId, array $needs): array
    {
        $needs = array_filter($needs, fn ($qty) => $qty > 0);

        if ($needs === [] || ! $this->enabled()) {
            return [];
        }

        $rows = $this->rowsWithLocation($warehouseId, array_keys($needs), lock: false)->groupBy('product_id');
        $balances = WarehouseStock::goodIn($warehouseId, array_keys($needs));
        $out = [];

        foreach ($needs as $productId => $need) {
            $productRows = $rows->get($productId, collect());
            $placed = (int) $productRows->sum('stock');
            $unplaced = max(0, (int) ($balances[$productId] ?? 0) - $placed);
            $locations = [];

            foreach ($this->pickOrder($productRows, 'stock') as $row) {
                if ($need <= 0) {
                    break;
                }

                $take = min((int) $row->stock, $need);

                if ($take > 0) {
                    $locations[] = ['id' => (int) $row->location_id, 'code' => (string) $row->code, 'quantity' => $take];
                    $need -= $take;
                }
            }

            $fromUnplaced = min($unplaced, $need);
            $need -= $fromUnplaced;

            $out[$productId] = ['locations' => $locations, 'unplaced' => $fromUnplaced, 'short' => max(0, $need)];
        }

        return $out;
    }

    /**
     * Ringkas saran menjadi teks pendek, mis. "A-01-02 (3), B-04 (2), belum di rak (1)".
     *
     * @param  array{locations: list<array{code: string, quantity: int}>, unplaced: int, short: int}|null  $suggestion
     */
    public static function describe(?array $suggestion): string
    {
        if (! $suggestion) {
            return '';
        }

        $parts = array_map(fn (array $l) => "{$l['code']} ({$l['quantity']})", $suggestion['locations']);

        if ($suggestion['unplaced'] > 0) {
            $parts[] = "belum di rak ({$suggestion['unplaced']})";
        }

        if ($suggestion['short'] > 0) {
            $parts[] = "kurang {$suggestion['short']}";
        }

        return implode(', ', $parts);
    }

    /**
     * Saldo lokasi satu barang di semua gudang: [{warehouse_id, location_id, code, stock, damaged_stock}].
     *
     * @return Collection<int, object>
     */
    public function forProduct(int $productId): Collection
    {
        return LocationStock::query()
            ->join('warehouse_locations as l', 'l.id', '=', 'location_stocks.location_id')
            ->where('location_stocks.product_id', $productId)
            ->where(fn ($q) => $q->where('location_stocks.stock', '>', 0)->orWhere('location_stocks.damaged_stock', '>', 0))
            ->orderBy('l.pick_sequence')
            ->orderBy('l.code')
            ->toBase()
            ->get([
                'location_stocks.warehouse_id', 'location_stocks.location_id', 'l.code', 'l.zone', 'l.is_active',
                'location_stocks.stock', 'location_stocks.damaged_stock',
            ]);
    }

    /**
     * Saldo lokasi barang di satu gudang: product_id => [{location_id, code, stock, damaged_stock}].
     *
     * @param  iterable<int>  $productIds
     * @return Collection<int, Collection<int, object>>
     */
    public function forProducts(int $warehouseId, iterable $productIds): Collection
    {
        $ids = collect($productIds)->map(fn ($id) => (int) $id)->unique()->values()->all();

        return $ids === [] ? collect() : $this->rowsWithLocation($warehouseId, $ids, lock: false)
            ->filter(fn ($row) => $row->stock > 0 || $row->damaged_stock > 0)
            ->groupBy('product_id');
    }

    /**
     * Barang yang belum ditempatkan: saldo gudang dikurangi jumlah di semua
     * lokasinya, per barang per gudang. Kueri tunggal untuk antrean Putaway.
     */
    public function unplacedQuery(?int $warehouseId = null): \Illuminate\Database\Query\Builder
    {
        $placed = LocationStock::query()->toBase()
            ->selectRaw('warehouse_id, product_id, SUM(stock) as placed, SUM(damaged_stock) as placed_damaged')
            ->groupBy('warehouse_id', 'product_id');

        // Tanpa alias: lingkup tenant memakai nama tabel lengkap.
        return WarehouseStock::query()->toBase()
            ->leftJoinSub($placed, 'p', fn ($join) => $join->on('p.warehouse_id', '=', 'warehouse_stocks.warehouse_id')->on('p.product_id', '=', 'warehouse_stocks.product_id'))
            ->when($warehouseId, fn ($q) => $q->where('warehouse_stocks.warehouse_id', $warehouseId))
            ->where(fn ($q) => $q
                ->whereRaw('warehouse_stocks.stock > COALESCE(p.placed, 0)')
                ->orWhereRaw('warehouse_stocks.damaged_stock > COALESCE(p.placed_damaged, 0)'))
            ->selectRaw('warehouse_stocks.warehouse_id, warehouse_stocks.product_id, warehouse_stocks.stock - COALESCE(p.placed, 0) as unplaced, warehouse_stocks.damaged_stock - COALESCE(p.placed_damaged, 0) as unplaced_damaged');
    }

    /**
     * Saran lokasi simpan: lokasi yang sudah berisi barang ini, lalu Lokasi
     * Rak di master barang. Bila jumlahnya diketahui dan rak itu tidak muat
     * (kapasitas rak), disarankan rak lain yang masih muat.
     */
    public function putawaySuggestion(Product $product, int $warehouseId, ?int $quantity = null): ?WarehouseLocation
    {
        $existing = LocationStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $product->id)
            ->where('stock', '>', 0)
            ->whereHas('location', fn ($q) => $q->active())
            ->orderByDesc('stock')
            ->first();

        $code = WarehouseLocation::normalizeCode($product->location);
        $location = $existing?->location ?? ($code === '' ? null : WarehouseLocation::query()->active()
            ->where('warehouse_id', $warehouseId)->where('code', $code)->first());

        return $this->roomFor($location, $product, $warehouseId, $quantity);
    }

    /**
     * Rak yang disarankan bila masih muat; bila penuh, rak lain yang muat
     * (atau rak semula bila tidak ada yang lain).
     */
    public function roomFor(?WarehouseLocation $location, Product $product, int $warehouseId, ?int $quantity): ?WarehouseLocation
    {
        if (! $location || ! $quantity || (! ($location->max_cbm > 0) && ! ($location->max_weight_kg > 0))) {
            return $location;
        }

        $capacity = app(LocationCapacity::class);

        if ($capacity->fits($location, $product, $quantity)) {
            return $location;
        }

        return $capacity->alternative($warehouseId, $product, $quantity, $location) ?? $location;
    }

    // -----------------------------------------------------------------

    public static function column(string $bucket): string
    {
        return $bucket === StockMovement::BUCKET_DAMAGED ? 'damaged_stock' : 'stock';
    }

    /**
     * @return Collection<int, LocationStock> location_id => baris (terkunci)
     */
    protected function lockedRows(int $productId, int $warehouseId): Collection
    {
        return LocationStock::query()
            ->lockForUpdate()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->get()
            ->each(function (LocationStock $row) {
                // Atribut lokasi untuk urutan ambil, tanpa kueri per baris.
                $row->setAttribute('code', null);
            })
            ->keyBy('location_id')
            ->pipe(function (Collection $rows) {
                if ($rows->isEmpty()) {
                    return $rows;
                }

                $locations = WarehouseLocation::query()->whereKey($rows->keys()->all())
                    ->get(['id', 'code', 'pick_sequence', 'is_active'])->keyBy('id');

                return $rows->each(function (LocationStock $row) use ($locations) {
                    $location = $locations->get($row->location_id);
                    $row->setAttribute('code', $location?->code);
                    $row->setAttribute('pick_sequence', $location?->pick_sequence ?? 0);
                });
            });
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, object>
     */
    protected function rowsWithLocation(int $warehouseId, array $productIds, bool $lock): Collection
    {
        return LocationStock::query()
            ->join('warehouse_locations as l', 'l.id', '=', 'location_stocks.location_id')
            ->where('location_stocks.warehouse_id', $warehouseId)
            ->whereIn('location_stocks.product_id', $productIds)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->toBase()
            ->get([
                'location_stocks.product_id', 'location_stocks.location_id', 'location_stocks.stock',
                'location_stocks.damaged_stock', 'l.code', 'l.zone', 'l.pick_sequence', 'l.is_active',
            ]);
    }

    /**
     * Urutan lokasi untuk diambil, menurut setelan klien. Lokasi kosong dibuang.
     *
     * @param  Collection<int, mixed>  $rows
     * @return Collection<int, mixed>
     */
    protected function pickOrder(Collection $rows, string $column): Collection
    {
        $strategy = self::strategy();

        return $rows
            ->filter(fn ($row) => (int) $row->{$column} > 0)
            ->sort(function ($a, $b) use ($strategy, $column) {
                $byStock = match ($strategy) {
                    self::STRATEGY_FEWEST => (int) $a->{$column} <=> (int) $b->{$column},
                    self::STRATEGY_MOST => (int) $b->{$column} <=> (int) $a->{$column},
                    default => 0,
                };

                return $byStock
                    ?: ((int) $a->pick_sequence <=> (int) $b->pick_sequence)
                    ?: strnatcasecmp((string) $a->code, (string) $b->code);
            })
            ->values();
    }

    /**
     * Tulis perubahan saldo lokasi dan jejaknya.
     *
     * @param  Collection<int, LocationStock>  $rows  baris terkunci, location_id => baris
     * @param  array<int, int>  $deltas  location_id => perubahan bertanda
     */
    protected function apply(int $productId, int $warehouseId, string $bucket, Collection $rows, array $deltas, Model $reference, string $description): void
    {
        $column = self::column($bucket);

        foreach ($deltas as $locationId => $delta) {
            if ($delta === 0) {
                continue;
            }

            $row = $rows->get($locationId) ?? new LocationStock([
                'warehouse_id' => $warehouseId,
                'location_id' => $locationId,
                'product_id' => $productId,
                'stock' => 0,
                'damaged_stock' => 0,
            ]);

            $balance = (int) $row->{$column} + $delta;

            if ($balance < 0) {
                throw ValidationException::withMessages(['items' => 'Saldo lokasi tidak mencukupi.']);
            }

            // Atribut bantu urutan ambil bukan kolom tabel.
            $row->offsetUnset('code');
            $row->offsetUnset('pick_sequence');
            $row->forceFill([$column => $balance])->save();
            $rows->put($locationId, $row);

            LocationMovement::create([
                'warehouse_id' => $warehouseId,
                'location_id' => $locationId,
                'product_id' => $productId,
                'bucket' => $bucket,
                'quantity' => $delta,
                'balance_after' => $balance,
                'reference_type' => $reference->getMorphClass(),
                'reference_id' => $reference->getKey(),
                'description' => mb_substr($description, 0, 255),
                'user_id' => auth()->id(),
            ]);
        }
    }

    protected function assertLocation(int $locationId, int $warehouseId, bool $mustBeActive): void
    {
        $location = WarehouseLocation::query()->whereKey($locationId)->first(['id', 'warehouse_id', 'code', 'is_active']);

        if (! $location || (int) $location->warehouse_id !== $warehouseId) {
            throw ValidationException::withMessages(['items' => 'Lokasi rak tidak ada di gudang dokumen ini.']);
        }

        if ($mustBeActive && ! $location->is_active) {
            throw ValidationException::withMessages(['items' => "Lokasi {$location->code} nonaktif."]);
        }
    }

    /** Saldo gudang satu barang, termasuk selisih saldo lama milik gudang default. */
    protected function warehouseBalance(Product $product, int $warehouseId, string $bucket): int
    {
        $rows = WarehouseStock::breakdown([$product->id]);

        return (int) ($rows[$product->id][$warehouseId][self::column($bucket)] ?? 0);
    }
}
