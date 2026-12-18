<?php

namespace App\Lots;

use App\Billing\ModuleAccess;
use App\Models\Product;
use App\Models\StockLot;
use App\Models\StockLotMovement;
use App\Models\StockMovement;
use App\Models\WarehouseStock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Saldo per batch (lot) dan urutan keluar FIFO / LIFO / FEFO.
 * Lihat docs/BATCH-KEDALUWARSA.md.
 *
 * Batch adalah rincian di bawah saldo gudang, sama seperti lokasi rak:
 * jumlah semua batch satu barang di satu gudang tidak pernah melebihi saldo
 * gudangnya, dan sisanya disebut "tanpa batch" (stok yang sudah ada sebelum
 * modul dinyalakan, temuan opname, impor stok). Karena itu semua dokumen
 * lama tetap berjalan tanpa memilih batch:
 *
 *  - Barang masuk (barang masuk, retur, hasil produksi, rakit ulang,
 *    pengganti pemasok) membuat/menambah batch: kode yang diisi petugas,
 *    atau nomor dokumennya.
 *  - Barang keluar tanpa batch dipilih dipotong menurut metode klien
 *    (FIFO/LIFO/FEFO). Stok "tanpa batch" dianggap paling tua.
 *  - Pindah stok dan pindah saldo (layak jual <-> karantina) membawa batch
 *    yang sama ke tujuan, jadi tanggal masuk dan kedaluwarsanya tidak hilang.
 *  - Pembatalan kiriman dan retur pesanan mengembalikan unit ke batch yang
 *    dulu dipakai.
 *
 * Semua penulisan saldo batch lewat kelas ini, di dalam transaksi
 * StockService::move (sesudah baris barang dan gudang dikunci).
 */
class LotLedger
{
    public const FIFO = 'fifo';

    public const LIFO = 'lifo';

    public const FEFO = 'fefo';

    public const METHODS = [
        self::FIFO => 'FIFO: masuk pertama, keluar pertama',
        self::FEFO => 'FEFO: kedaluwarsa pertama, keluar pertama',
        self::LIFO => 'LIFO: masuk terakhir, keluar pertama',
    ];

    public const COST_AVERAGE = 'average';

    public const COST_LOT = 'lot';

    /** Modul Batch & Kedaluwarsa terbuka untuk tenant aktif. */
    public function enabled(): bool
    {
        return ModuleAccess::active(ModuleAccess::LOTS);
    }

    public static function method(): string
    {
        $value = (string) module_setting('lots.method');

        return array_key_exists($value, self::METHODS) ? $value : self::FIFO;
    }

    /**
     * Metode HPP yang benar-benar dipakai. LIFO tidak diakui PSAK 14 maupun
     * pajak untuk menilai persediaan, jadi bila urutan keluarnya LIFO, nilai
     * persediaan tetap rata-rata bergerak.
     */
    public static function costing(): string
    {
        return module_setting('lots.costing') === self::COST_LOT && self::method() !== self::LIFO
            ? self::COST_LOT
            : self::COST_AVERAGE;
    }

    public function lotCosting(): bool
    {
        return $this->enabled() && self::costing() === self::COST_LOT;
    }

    public static function nearExpiryDays(): int
    {
        return max(1, (int) (module_setting('lots.near_expiry_days') ?? 30));
    }

    public static function column(string $bucket): string
    {
        return $bucket === StockMovement::BUCKET_DAMAGED ? 'damaged_stock' : 'stock';
    }

    /**
     * Ikuti satu mutasi stok gudang ke saldo batch. Dipanggil dari
     * StockService::move di dalam transaksinya.
     *
     * $spec (semua opsional):
     *  - code, expiry, cost   batch tujuan barang masuk (cost = harga pokok per unit)
     *  - lot_id               barang keluar dari batch tertentu dulu (sisanya menurut metode)
     *  - carry                barang masuk membawa batch yang baru saja keluar
     *                         (list<array{lot: StockLot, quantity: int}>)
     *  - restore              barang masuk dikembalikan ke batch yang dulu dipakai dokumen ini
     *
     * Tanpa code/carry/restore, barang masuk tercatat "tanpa batch".
     *
     * @param  int  $warehouseBalance  saldo gudang (bucket ini) sesudah mutasi
     * @param  array<string, mixed>  $spec
     * @return array{taken: list<array{lot: StockLot, quantity: int}>, unit_cost: float|null}|null
     */
    public function afterMove(
        Product $product,
        int $warehouseId,
        string $bucket,
        string $type,
        int $quantity,
        int $warehouseBalance,
        Model $reference,
        string $description,
        array $spec = [],
    ): ?array {
        if (! $this->enabled()) {
            return null;
        }

        $column = self::column($bucket);
        $rows = $this->lockedRows($product->id, $warehouseId);
        $fallbackCost = $product->cost === null ? null : (float) $product->cost;

        if ($type === 'in') {
            $pieces = $this->incoming($product, $warehouseId, $rows, $quantity, $reference, $spec);
            $value = 0.0;
            $valued = 0;

            foreach ($pieces as ['lot' => $lot, 'quantity' => $units]) {
                $this->apply($lot, $bucket, $units, $reference, $description);
                $cost = $lot->unit_cost ?? $fallbackCost;
                $value += $units * (float) $cost;
                $valued += $units;
            }

            // Sisa tanpa batch dinilai dengan HPP barang.
            $value += ($quantity - $valued) * (float) $fallbackCost;

            return ['taken' => $pieces, 'unit_cost' => $quantity > 0 && ($fallbackCost !== null || $valued > 0) ? round($value / $quantity, 4) : null];
        }

        $before = $warehouseBalance + $quantity;
        $placed = (int) $rows->sum($column);
        $unlotted = max(0, $before - $placed);
        $need = $quantity;
        $taken = [];

        if (! empty($spec['lot_id'])) {
            $lot = $rows->get((int) $spec['lot_id']);
            $here = (int) ($lot?->{$column} ?? 0);

            if (! $lot || $here < $quantity) {
                $code = $lot?->lot_code ?? StockLot::query()->whereKey($spec['lot_id'])->value('lot_code') ?? '-';

                throw ValidationException::withMessages([
                    'items' => "Stok {$product->name} batch {$code} di gudang ini tinggal {$here} {$product->unit}.",
                ]);
            }

            $taken[$lot->id] = $quantity;
            $need = 0;
        }

        foreach ($this->pickOrder($rows, $column, $bucket, $unlotted) as $row) {
            if ($need <= 0) {
                break;
            }

            if ($row === null) {
                $take = min($unlotted, $need);
                $unlotted -= $take;
                $need -= $take;

                continue;
            }

            $available = (int) $row->{$column} - ($taken[$row->id] ?? 0);
            $take = min($available, $need);

            if ($take > 0) {
                $taken[$row->id] = ($taken[$row->id] ?? 0) + $take;
                $need -= $take;
            }
        }

        $pieces = [];
        $value = 0.0;
        $valued = 0;

        foreach ($taken as $lotId => $units) {
            $lot = $rows->get($lotId);
            $this->apply($lot, $bucket, -$units, $reference, $description);
            $pieces[] = ['lot' => $lot, 'quantity' => $units];
            $value += $units * (float) ($lot->unit_cost ?? $fallbackCost);
            $valued += $units;
        }

        $value += ($quantity - $valued) * (float) $fallbackCost;

        // Penjaga: batch tidak boleh memuat lebih dari saldo gudang (mis.
        // modul sempat dimatikan sementara barang tetap keluar).
        $this->trimExcess($rows, $column, $bucket, $warehouseBalance, $reference, $description);

        return ['taken' => $pieces, 'unit_cost' => $quantity > 0 && ($fallbackCost !== null || $valued > 0) ? round($value / $quantity, 4) : null];
    }

    /**
     * HPP barang = rata-rata tertimbang lapisan batch yang masih ada (metode
     * HPP "ikuti batch"). Stok tanpa batch dinilai dengan HPP lama.
     */
    public function refreshProductCost(Product $product): void
    {
        $total = (int) $product->stock + (int) $product->damaged_stock;
        $old = $product->cost === null ? null : (float) $product->cost;

        if ($total <= 0) {
            return;
        }

        $lots = StockLot::query()->where('product_id', $product->id)->withStock()->get(['stock', 'damaged_stock', 'unit_cost']);
        $units = 0;
        $value = 0.0;
        $known = $old !== null;

        foreach ($lots as $lot) {
            $qty = (int) $lot->stock + (int) $lot->damaged_stock;
            $cost = $lot->unit_cost ?? $old;
            $known = $known || $lot->unit_cost !== null;
            $units += $qty;
            $value += $qty * (float) $cost;
        }

        if (! $known) {
            return;
        }

        $value += max(0, $total - $units) * (float) $old;
        $product->forceFill(['cost' => round($value / $total, 2)])->saveQuietly();
    }

    /**
     * Saran batch ambil untuk sekumpulan kebutuhan di satu gudang, dengan
     * urutan yang sama seperti pemotongan stok saat barang keluar.
     *
     * @param  array<int, int>  $needs  product_id => unit
     * @return array<int, array{lots: list<array{id: int, code: string, expiry_date: string|null, expired: bool, quantity: int}>, unlotted: int, short: int}>
     */
    public function suggest(int $warehouseId, array $needs): array
    {
        $needs = array_filter($needs, fn ($qty) => $qty > 0);

        if ($needs === [] || ! $this->enabled()) {
            return [];
        }

        $lots = StockLot::query()->where('warehouse_id', $warehouseId)->whereIn('product_id', array_keys($needs))
            ->where('stock', '>', 0)->get()->groupBy('product_id');
        $balances = WarehouseStock::goodIn($warehouseId, array_keys($needs));
        $out = [];

        foreach ($needs as $productId => $need) {
            $rows = ($lots->get($productId) ?? collect())->keyBy('id');
            $unlotted = max(0, (int) ($balances[$productId] ?? 0) - (int) $rows->sum('stock'));
            $list = [];
            $fromUnlotted = 0;

            foreach ($this->pickOrder($rows, 'stock', StockMovement::BUCKET_GOOD, $unlotted) as $row) {
                if ($need <= 0) {
                    break;
                }

                if ($row === null) {
                    $fromUnlotted = min($unlotted, $need);
                    $need -= $fromUnlotted;

                    continue;
                }

                $take = min((int) $row->stock, $need);
                $list[] = [
                    'id' => (int) $row->id,
                    'code' => (string) $row->lot_code,
                    'expiry_date' => $row->expiry_date?->toDateString(),
                    'expired' => $row->isExpired(),
                    'quantity' => $take,
                ];
                $need -= $take;
            }

            $out[$productId] = ['lots' => $list, 'unlotted' => $fromUnlotted, 'short' => max(0, $need)];
        }

        return $out;
    }

    /**
     * Ringkas saran menjadi teks pendek, mis. "B2401 exp 12/01/27 (3), tanpa batch (1)".
     *
     * @param  array{lots: list<array{code: string, expiry_date: string|null, expired: bool, quantity: int}>, unlotted: int, short: int}|null  $suggestion
     */
    public static function describe(?array $suggestion): string
    {
        if (! $suggestion) {
            return '';
        }

        $parts = array_map(function (array $lot) {
            $expiry = $lot['expiry_date'] ? ' exp '.Carbon::parse($lot['expiry_date'])->format('d/m/y') : '';
            $flag = $lot['expired'] ? ' KEDALUWARSA' : '';

            return "{$lot['code']}{$expiry}{$flag} ({$lot['quantity']})";
        }, $suggestion['lots']);

        if ($suggestion['unlotted'] > 0) {
            $parts[] = "tanpa batch ({$suggestion['unlotted']})";
        }

        if ($suggestion['short'] > 0) {
            $parts[] = "kurang {$suggestion['short']}";
        }

        return implode(', ', $parts);
    }

    /**
     * Saldo batch satu barang di semua gudang, urut menurut metode keluar.
     *
     * @return Collection<int, StockLot>
     */
    public function forProduct(int $productId): Collection
    {
        $lots = StockLot::query()->with('warehouse:id,name,code')->where('product_id', $productId)->withStock()->get();

        return $this->pickOrder($lots->keyBy('id'), 'stock', StockMovement::BUCKET_GOOD, 0)
            ->filter()
            ->concat($lots->where('stock', 0))
            ->values();
    }

    /**
     * Ubah kode batch / tanggal kedaluwarsa. Saldo tidak berubah.
     */
    public function rename(StockLot $lot, string $code, ?string $expiry): StockLot
    {
        $code = self::normalizeCode($code);

        if ($code === '') {
            throw ValidationException::withMessages(['lot_code' => 'Kode batch wajib diisi.']);
        }

        $clash = StockLot::query()->where('warehouse_id', $lot->warehouse_id)->where('product_id', $lot->product_id)
            ->where('lot_code', $code)->whereKeyNot($lot->id)->exists();

        if ($clash) {
            throw ValidationException::withMessages(['lot_code' => "Batch {$code} sudah ada untuk barang ini di gudang yang sama."]);
        }

        $lot->forceFill(['lot_code' => $code, 'expiry_date' => $expiry ?: null])->save();

        return $lot;
    }

    public static function normalizeCode(?string $code): string
    {
        return mb_substr(mb_strtoupper(trim((string) $code)), 0, 60);
    }

    // -----------------------------------------------------------------

    /**
     * Batch tujuan barang masuk.
     *
     * @param  Collection<int, StockLot>  $rows
     * @param  array<string, mixed>  $spec
     * @return list<array{lot: StockLot, quantity: int}>
     */
    protected function incoming(Product $product, int $warehouseId, Collection $rows, int $quantity, Model $reference, array $spec): array
    {
        $pieces = [];
        $left = $quantity;

        // Batch yang baru saja keluar dari gudang/saldo lain di dokumen yang sama.
        foreach ($spec['carry'] ?? [] as ['lot' => $source, 'quantity' => $units]) {
            $units = min($units, $left);

            if ($units <= 0) {
                continue;
            }

            $pieces[] = ['lot' => $this->twin($source, $warehouseId, $rows), 'quantity' => $units];
            $left -= $units;
        }

        // Kembali ke batch yang dulu dipakai dokumen ini (batal kirim, retur).
        if ($left > 0 && ($spec['restore'] ?? null) instanceof Model) {
            foreach ($this->restorable($spec['restore'], $product->id, $spec['restore_bucket'] ?? null) as $lotId => $units) {
                $units = min($units, $left);
                $source = StockLot::query()->find($lotId);

                if ($units <= 0 || ! $source) {
                    continue;
                }

                $pieces[] = ['lot' => $this->twin($source, $warehouseId, $rows), 'quantity' => $units];
                $left -= $units;
            }
        }

        $code = self::normalizeCode($spec['code'] ?? null);

        if ($left > 0 && $code !== '') {
            $expiry = filled($spec['expiry'] ?? null) ? Carbon::parse($spec['expiry'])->toDateString() : null;
            $lot = $rows->first(fn (StockLot $row) => $row->lot_code === $code);

            if ($lot) {
                $current = $lot->expiry_date?->toDateString();

                if ($expiry && $current && $current !== $expiry) {
                    throw ValidationException::withMessages([
                        'items' => "Batch {$code} untuk {$product->name} sudah tercatat dengan kedaluwarsa ".Carbon::parse($current)->format('d/m/Y').'. Pakai kode batch lain atau samakan tanggalnya.',
                    ]);
                }

                if ($expiry && ! $current) {
                    $lot->expiry_date = $expiry;
                }

                // Harga pokok batch yang bertambah: rata-rata tertimbang.
                $cost = array_key_exists('cost', $spec) && $spec['cost'] !== null ? (float) $spec['cost'] : null;
                $have = (int) $lot->stock + (int) $lot->damaged_stock;

                if ($cost !== null) {
                    $lot->unit_cost = $lot->unit_cost === null || $have === 0
                        ? $cost
                        : round((($have * $lot->unit_cost) + ($left * $cost)) / ($have + $left), 4);
                }
            } else {
                $lot = new StockLot([
                    'warehouse_id' => $warehouseId,
                    'product_id' => $product->id,
                    'lot_code' => $code,
                    'expiry_date' => $expiry,
                    'received_at' => now(),
                    'unit_cost' => isset($spec['cost']) && $spec['cost'] !== null ? (float) $spec['cost'] : ($product->cost === null ? null : (float) $product->cost),
                    'stock' => 0,
                    'damaged_stock' => 0,
                    'source_type' => $reference->getMorphClass(),
                    'source_id' => $reference->getKey(),
                ]);
                $lot->save();
                $rows->put($lot->id, $lot);
            }

            $pieces[] = ['lot' => $lot, 'quantity' => $left];
        }

        return $pieces;
    }

    /**
     * Batch kembar di gudang tujuan (kode sama), dibuat bila belum ada, dengan
     * tanggal masuk, kedaluwarsa, dan harga pokok yang sama.
     *
     * @param  Collection<int, StockLot>  $rows
     */
    protected function twin(StockLot $source, int $warehouseId, Collection $rows): StockLot
    {
        if ((int) $source->warehouse_id === $warehouseId) {
            return $rows->get($source->id) ?? $source;
        }

        $lot = $rows->first(fn (StockLot $row) => $row->lot_code === $source->lot_code);

        if ($lot) {
            if (! $lot->expiry_date && $source->expiry_date) {
                $lot->expiry_date = $source->expiry_date;
            }

            if ($source->received_at && $source->received_at->lt($lot->received_at)) {
                $lot->received_at = $source->received_at;
            }

            return $lot;
        }

        $lot = new StockLot([
            'warehouse_id' => $warehouseId,
            'product_id' => $source->product_id,
            'lot_code' => $source->lot_code,
            'expiry_date' => $source->expiry_date,
            'received_at' => $source->received_at ?? now(),
            'unit_cost' => $source->unit_cost,
            'stock' => 0,
            'damaged_stock' => 0,
            'source_type' => $source->source_type,
            'source_id' => $source->source_id,
        ]);
        $lot->save();
        $rows->put($lot->id, $lot);

        return $lot;
    }

    /**
     * Unit yang dikeluarkan dokumen ini dari tiap batch dan belum dikembalikan.
     *
     * @return array<int, int> lot_id => unit
     */
    protected function restorable(Model $document, int $productId, ?string $bucket): array
    {
        return StockLotMovement::query()
            ->where('reference_type', $document->getMorphClass())
            ->where('reference_id', $document->getKey())
            ->where('product_id', $productId)
            ->when($bucket, fn ($q) => $q->where('bucket', $bucket))
            ->groupBy('lot_id')
            ->selectRaw('lot_id, SUM(quantity) as net')
            ->pluck('net', 'lot_id')
            ->map(fn ($net) => -(int) $net)
            ->filter(fn ($units) => $units > 0)
            ->sortKeys()
            ->all();
    }

    /**
     * Urutan batch untuk diambil menurut metode klien. null = stok tanpa
     * batch, yang dianggap paling tua (masuk sebelum batch mana pun, tanpa
     * tanggal kedaluwarsa). Untuk stok layak jual, batch yang sudah
     * kedaluwarsa selalu paling akhir supaya tidak terkirim ke pembeli
     * selama masih ada stok lain.
     *
     * @param  Collection<int, StockLot>  $rows
     * @return Collection<int, StockLot|null>
     */
    protected function pickOrder(Collection $rows, string $column, string $bucket, int $unlotted): Collection
    {
        $method = self::method();
        $today = Carbon::today()->toDateString();
        $expiredLast = $bucket === StockMovement::BUCKET_GOOD;

        $items = $rows->filter(fn ($row) => (int) $row->{$column} > 0)->values();

        if ($unlotted > 0) {
            $items->push(null);
        }

        $received = fn (?StockLot $row) => $row === null ? '0000' : (string) $row->received_at?->format('Y-m-d H:i:s');
        $expiry = fn (?StockLot $row) => $row?->expiry_date?->toDateString();

        return $items->sort(function (?StockLot $a, ?StockLot $b) use ($method, $today, $expiredLast, $received, $expiry) {
            if ($expiredLast) {
                $ae = $expiry($a) !== null && $expiry($a) <= $today;
                $be = $expiry($b) !== null && $expiry($b) <= $today;

                if ($ae !== $be) {
                    return $ae <=> $be;
                }
            }

            $byDate = match ($method) {
                // Tanpa tanggal kedaluwarsa (termasuk tanpa batch) sesudah yang bertanggal.
                self::FEFO => [$expiry($a) === null, $expiry($a)] <=> [$expiry($b) === null, $expiry($b)],
                default => 0,
            };

            $byReceived = $method === self::LIFO
                ? $received($b) <=> $received($a)
                : $received($a) <=> $received($b);

            return $byDate ?: $byReceived ?: ((int) $a?->id <=> (int) $b?->id);
        })->values();
    }

    /**
     * @return Collection<int, StockLot> id => baris (terkunci)
     */
    protected function lockedRows(int $productId, int $warehouseId): Collection
    {
        return StockLot::query()
            ->lockForUpdate()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->get()
            ->keyBy('id');
    }

    /** @param  Collection<int, StockLot>  $rows */
    protected function trimExcess(Collection $rows, string $column, string $bucket, int $warehouseBalance, Model $reference, string $description): void
    {
        $excess = (int) $rows->sum($column) - $warehouseBalance;

        if ($excess <= 0) {
            return;
        }

        foreach ($this->pickOrder($rows, $column, $bucket, 0)->filter()->reverse() as $lot) {
            if ($excess <= 0) {
                break;
            }

            $take = min((int) $lot->{$column}, $excess);

            if ($take > 0) {
                $this->apply($lot, $bucket, -$take, $reference, $description);
                $excess -= $take;
            }
        }
    }

    protected function apply(StockLot $lot, string $bucket, int $delta, Model $reference, string $description): void
    {
        if ($delta === 0) {
            return;
        }

        $column = self::column($bucket);
        $balance = (int) $lot->{$column} + $delta;

        if ($balance < 0) {
            throw ValidationException::withMessages(['items' => "Saldo batch {$lot->lot_code} tidak mencukupi."]);
        }

        $lot->forceFill([$column => $balance])->save();

        StockLotMovement::create([
            'lot_id' => $lot->id,
            'warehouse_id' => $lot->warehouse_id,
            'product_id' => $lot->product_id,
            'bucket' => $bucket,
            'quantity' => $delta,
            'balance_after' => $balance,
            'unit_cost' => $lot->unit_cost,
            'reference_type' => $reference->getMorphClass(),
            'reference_id' => $reference->getKey(),
            'description' => mb_substr($description, 0, 255),
            'user_id' => auth()->id(),
        ]);
    }
}
