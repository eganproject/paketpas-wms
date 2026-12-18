<?php

namespace App\Picking;

use App\Billing\ModuleAccess;
use App\Locations\LocationLedger;
use App\Models\Outbound;
use App\Models\PickBatch;
use App\Models\PickBatchItem;
use App\Models\PickBatchLine;
use App\Models\PickBatchOrder;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Modules\Definitions\Picking;
use App\Services\OrderPlanner;
use App\Services\ShipmentOrderResolver;
use App\Support\NormalizesScanCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Picking gelombang. Lihat docs/PICKING-GELOMBANG.md.
 *
 *   buat gelombang ─▶ ambil (scan lokasi + barang, urut jalur) ─▶ sortir ke slot ─▶ QC Kemas
 *
 * Stok tidak bergerak di sini: barang hanya pindah dari rak ke meja sortir.
 * Stok gudang dan stok rak tetap berkurang saat Serah Terima, dengan urutan
 * lokasi ambil yang sama seperti saran di daftar ambil (LocationLedger).
 */
class BatchPicker
{
    use NormalizesScanCode;

    public function __construct(
        protected ShipmentOrderResolver $resolver,
        protected LocationLedger $ledger,
    ) {}

    public static function enabled(): bool
    {
        return ModuleAccess::active(ModuleAccess::BATCH_PICKING);
    }

    public static function maxOrders(): int
    {
        $value = (int) module_setting(Picking::MAX_ORDERS);

        return $value >= 2 ? min($value, 200) : 30;
    }

    /** Wajib scan lokasi sebelum barang (hanya bila Lokasi Rak aktif). */
    public function requiresLocationScan(): bool
    {
        return (bool) module_setting(Picking::REQUIRE_LOCATION_SCAN) && $this->ledger->enabled();
    }

    /**
     * Resi yang bisa masuk gelombang di satu gudang: belum mulai dikemas,
     * stoknya siap, dan tidak sedang dipegang gelombang lain (atau sudah
     * tersortir menunggu QC Kemas).
     */
    public function candidates(int $warehouseId): Builder
    {
        $isDefault = $warehouseId === Warehouse::defaultId();

        return ShipmentOrder::query()
            ->notStarted()
            ->where('shipment_orders.stock_status', OrderPlanner::READY)
            ->where(fn (Builder $q) => $q
                ->where('shipment_orders.warehouse_id', $warehouseId)
                ->when($isDefault, fn (Builder $q) => $q->orWhereNull('shipment_orders.warehouse_id')))
            ->whereDoesntHave('pickBatchOrders', fn (Builder $q) => $q
                ->whereHas('batch', fn (Builder $b) => $b->where('status', '!=', PickBatch::STATUS_CANCELLED))
                ->where(fn (Builder $q) => $q
                    ->whereNotNull('pick_batch_orders.sorted_at')
                    ->orWhereHas('batch', fn (Builder $b) => $b->whereIn('status', PickBatch::ACTIVE))));
    }

    /**
     * Buat gelombang dari resi terpilih. Slot sortir dibagi menurut urgensi
     * (prioritas, batas kirim, waktu bayar), jadi slot 1 paling mendesak.
     *
     * @param  list<int|string>  $orderIds
     */
    public function create(int $warehouseId, array $orderIds, ?string $note, ?User $user): PickBatch
    {
        $ids = collect($orderIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $max = self::maxOrders();

        if ($ids === []) {
            throw ValidationException::withMessages(['orders' => 'Pilih minimal satu pesanan.']);
        }

        if (count($ids) > $max) {
            throw ValidationException::withMessages(['orders' => "Satu gelombang paling banyak {$max} pesanan (Pengaturan Modul › Picking Gelombang)."]);
        }

        return DB::transaction(function () use ($warehouseId, $ids, $note, $user) {
            // Dikunci dulu: dua orang yang membuat gelombang bersamaan tidak
            // boleh sama-sama mengambil resi yang sama.
            ShipmentOrder::query()->whereKey($ids)->lockForUpdate()->get(['id']);

            $orders = $this->candidates($warehouseId)
                ->whereKey($ids)
                ->with('items.product')
                ->mostUrgentFirst()
                ->get();

            if ($orders->count() !== count($ids)) {
                $gone = count($ids) - $orders->count();

                throw ValidationException::withMessages([
                    'orders' => "{$gone} pesanan sudah tidak bisa masuk gelombang (sudah mulai dikemas, batal, stok kurang, beda gudang, atau sudah di gelombang lain). Muat ulang daftarnya.",
                ]);
            }

            $batch = PickBatch::create([
                'code' => PickBatch::nextCode(),
                'warehouse_id' => $warehouseId,
                'status' => PickBatch::STATUS_PICKING,
                'note' => filled($note) ? $note : null,
                'user_id' => $user?->id,
            ]);

            $needs = [];

            foreach ($orders->values() as $index => $order) {
                $perProduct = [];

                foreach ($this->resolver->toOutboundLines($order)->items as $line) {
                    $perProduct[(int) $line['product_id']] = ($perProduct[(int) $line['product_id']] ?? 0) + (int) $line['quantity'];
                }

                $batchOrder = $batch->orders()->create([
                    'shipment_order_id' => $order->id,
                    'slot' => $index + 1,
                ]);

                $batchOrder->lines()->createMany(collect($perProduct)->map(fn (int $quantity, int $productId) => [
                    'pick_batch_id' => $batch->id,
                    'product_id' => $productId,
                    'quantity' => $quantity,
                ])->values()->all());

                foreach ($perProduct as $productId => $quantity) {
                    $needs[$productId] = ($needs[$productId] ?? 0) + $quantity;
                }
            }

            $this->buildPickList($batch, $warehouseId, $needs);

            return $batch;
        });
    }

    /**
     * Daftar ambil: kebutuhan per barang dipecah ke lokasi menurut urutan ambil
     * (sama dengan yang dipotong saat Serah Terima), lalu diurutkan sepanjang
     * jalur gudang supaya picker berjalan satu arah.
     *
     * @param  array<int, int>  $needs  product_id => unit
     */
    protected function buildPickList(PickBatch $batch, int $warehouseId, array $needs): void
    {
        $products = Product::query()->whereKey(array_keys($needs))->get(['id', 'sku', 'location'])->keyBy('id');
        $suggestions = $this->ledger->suggest($warehouseId, $needs);
        $rows = [];

        foreach ($needs as $productId => $quantity) {
            $product = $products->get($productId);
            $suggestion = $suggestions[$productId] ?? null;

            if ($suggestion !== null) {
                foreach ($suggestion['locations'] as $location) {
                    $rows[] = ['product_id' => $productId, 'location_id' => $location['id'], 'location_code' => $location['code'], 'quantity' => $location['quantity'], 'sku' => $product?->sku];
                }

                $rest = $suggestion['unplaced'] + $suggestion['short'];

                if ($rest > 0) {
                    $rows[] = ['product_id' => $productId, 'location_id' => null, 'location_code' => null, 'quantity' => $rest, 'sku' => $product?->sku];
                }

                continue;
            }

            // Tanpa modul Lokasi Rak: teks Lokasi Rak di master barang (bila ada).
            $code = WarehouseLocation::normalizeCode($product?->location);
            $rows[] = ['product_id' => $productId, 'location_id' => null, 'location_code' => $code !== '' ? $code : null, 'quantity' => $quantity, 'sku' => $product?->sku];
        }

        $sequence = WarehouseLocation::query()
            ->whereKey(collect($rows)->pluck('location_id')->filter()->unique()->all())
            ->pluck('pick_sequence', 'id');

        usort($rows, function (array $a, array $b) use ($sequence) {
            $rank = fn (array $row) => $row['location_id'] ? 0 : ($row['location_code'] ? 1 : 2);

            return ($rank($a) <=> $rank($b))
                ?: ((int) ($sequence[$a['location_id']] ?? 0) <=> (int) ($sequence[$b['location_id']] ?? 0))
                ?: strnatcasecmp((string) $a['location_code'], (string) $b['location_code'])
                ?: strnatcasecmp((string) $a['sku'], (string) $b['sku']);
        });

        $batch->items()->createMany(array_map(fn (array $row, int $index) => [
            'product_id' => $row['product_id'],
            'location_id' => $row['location_id'],
            'location_code' => $row['location_code'],
            'sequence' => $index + 1,
            'quantity' => $row['quantity'],
        ], $rows, array_keys($rows)));
    }

    /* ------------------------------------------------------------ ambil -- */

    /**
     * Scan di tahap ambil: label lokasi (menandai rak tempat picker berdiri)
     * atau barang (menambah jumlah diambil).
     *
     * @return array<string, mixed>
     */
    public function scanPick(PickBatch $batch, string $code, int $quantity = 1, ?int $locationId = null, ?User $user = null): array
    {
        $this->guard($batch, PickBatch::STATUS_PICKING, 'Gelombang ini sudah tidak dalam tahap ambil.');

        if ($quantity < 1) {
            throw ValidationException::withMessages(['code' => 'Jumlah minimal 1.']);
        }

        if ($this->normalize($code) === '') {
            throw ValidationException::withMessages(['code' => 'Kode tidak terbaca. Ulangi scan.']);
        }

        $location = $this->ledger->enabled()
            ? WarehouseLocation::query()
                ->where('warehouse_id', $batch->warehouse_id)
                ->where('code', WarehouseLocation::normalizeCode($code))
                ->first()
            : null;

        if ($location && $batch->items()->where('location_id', $location->id)->exists()) {
            return $this->locationReply($batch, $location);
        }

        $product = Product::findByCode($code);

        if (! $product) {
            throw ValidationException::withMessages([
                'code' => $location
                    ? "Lokasi {$location->code} tidak ada di daftar ambil gelombang ini."
                    : "Kode {$code} tidak dikenali sebagai lokasi, barcode, maupun SKU.",
            ]);
        }

        if ($product->isBundle()) {
            throw ValidationException::withMessages(['code' => "{$product->sku} adalah paket · ambil dan scan barang isinya satu per satu"]);
        }

        return DB::transaction(function () use ($batch, $product, $quantity, $locationId, $user) {
            $items = $batch->items()->where('product_id', $product->id)->orderBy('sequence')->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['code' => "{$product->name} (SKU {$product->sku}) tidak ada di gelombang ini."]);
            }

            $open = $items->filter(fn (PickBatchItem $item) => $item->remaining() > 0)->values();

            if ($open->isEmpty()) {
                throw ValidationException::withMessages([
                    'code' => "{$product->sku} sudah lengkap diambil · {$items->sum('picked_quantity')} {$product->unit}",
                ]);
            }

            if ($this->requiresLocationScan() && $open->contains(fn (PickBatchItem $item) => $item->location_id !== null)) {
                $codes = $open->pluck('location_code')->filter()->unique()->implode(', ');

                if (! $locationId) {
                    throw ValidationException::withMessages(['code' => "Scan label lokasi rak dulu · {$product->sku} ada di {$codes}"]);
                }

                if (! $open->contains('location_id', $locationId)) {
                    throw ValidationException::withMessages(['code' => "{$product->sku} tidak diambil dari rak ini · ambil di {$codes}"]);
                }
            }

            $total = (int) $open->sum(fn (PickBatchItem $item) => $item->remaining());

            if ($quantity > $total) {
                throw ValidationException::withMessages(['code' => "{$product->sku} sisa {$total} {$product->unit} · tidak bisa +{$quantity}"]);
            }

            // Lokasi tempat picker berdiri didahulukan, lalu urutan jalur.
            $ordered = $open->sortBy(fn (PickBatchItem $item) => [$item->location_id === $locationId && $locationId ? 0 : 1, $item->sequence])->values();
            $left = $quantity;
            $touched = null;

            foreach ($ordered as $item) {
                if ($left <= 0) {
                    break;
                }

                $take = min($item->remaining(), $left);
                // Bersyarat di database: scanner yang terpicu dua kali tidak
                // boleh membuat jumlah diambil melewati kebutuhan.
                $applied = PickBatchItem::query()->whereKey($item->id)
                    ->whereRaw('picked_quantity + short_quantity + ? <= quantity', [$take])
                    ->increment('picked_quantity', $take);

                if ($applied === 0) {
                    throw ValidationException::withMessages(['code' => "{$product->sku} sudah lengkap · scan ganda diabaikan"]);
                }

                $item->picked_quantity += $take;
                $left -= $take;
                $touched ??= $item;
            }

            if ($batch->picker_id === null && $user) {
                $batch->forceFill(['picker_id' => $user->id])->save();
            }

            $picked = (int) $items->sum('picked_quantity');
            $needed = (int) $items->sum('quantity');
            $done = $this->closePickingIfComplete($batch);

            return [
                'type' => 'item',
                'message' => ($quantity > 1 ? "+{$quantity} · " : '')."{$product->sku} · {$picked}/{$needed} {$product->unit}"
                    .($touched?->location_code ? " · {$touched->location_code}" : ''),
                'item_id' => $touched?->id,
                'sku' => $product->sku,
                'completed' => $items->every(fn (PickBatchItem $item) => $item->remaining() === 0),
                'batch_picked' => $done,
            ];
        });
    }

    /** @return array<string, mixed> */
    protected function locationReply(PickBatch $batch, WarehouseLocation $location): array
    {
        $items = $batch->items()->where('location_id', $location->id)->get();
        $open = $items->filter(fn (PickBatchItem $item) => $item->remaining() > 0);
        $units = (int) $open->sum(fn (PickBatchItem $item) => $item->remaining());

        return [
            'type' => 'location',
            'location' => ['id' => $location->id, 'code' => $location->code],
            'message' => $open->isEmpty()
                ? "Rak {$location->code} sudah selesai diambil"
                : "Rak {$location->code} · ambil {$open->count()} barang ({$units} unit)",
            'completed' => $open->isEmpty(),
        ];
    }

    /**
     * Nyatakan barang di satu baris tidak ada/kurang di rak (atau hapus
     * pernyataan itu dengan 0). Pesanan yang kekurangan barang tidak akan
     * lengkap tersortir dan kembali ke antrean QC Kemas biasa.
     */
    public function markShort(PickBatch $batch, PickBatchItem $item, int $quantity): string
    {
        $this->guard($batch, PickBatch::STATUS_PICKING, 'Gelombang ini sudah tidak dalam tahap ambil.');

        return DB::transaction(function () use ($batch, $item, $quantity) {
            $item = PickBatchItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $max = $item->quantity - $item->picked_quantity;

            if ($quantity < 0 || $quantity > $max) {
                throw ValidationException::withMessages(['quantity' => "Jumlah kurang antara 0 sampai {$max}."]);
            }

            $item->forceFill(['short_quantity' => $quantity])->save();
            $this->closePickingIfComplete($batch);

            return $quantity > 0 ? "Dicatat kurang {$quantity} unit." : 'Catatan kurang dihapus.';
        });
    }

    /** Ulangi satu baris dari nol (jumlah diambil & kurang dikosongkan). */
    public function resetItem(PickBatch $batch, PickBatchItem $item): void
    {
        $this->guard($batch, PickBatch::STATUS_PICKING, 'Gelombang ini sudah tidak dalam tahap ambil.');

        $item->forceFill(['picked_quantity' => 0, 'short_quantity' => 0])->save();
    }

    /**
     * Selesai ambil: yang belum diambil dicatat kurang, lalu lanjut sortir.
     */
    public function finishPicking(PickBatch $batch): void
    {
        $this->guard($batch, PickBatch::STATUS_PICKING, 'Gelombang ini sudah tidak dalam tahap ambil.');

        DB::transaction(function () use ($batch) {
            $batch->items()
                ->whereRaw('picked_quantity + short_quantity < quantity')
                ->update(['short_quantity' => DB::raw('quantity - picked_quantity')]);

            if (! $batch->items()->where('picked_quantity', '>', 0)->exists()) {
                throw ValidationException::withMessages(['batch' => 'Belum ada barang yang diambil. Batalkan gelombangnya bila memang tidak jadi.']);
            }

            $batch->forceFill(['status' => PickBatch::STATUS_SORTING, 'picked_at' => now()])->save();
        });
    }

    protected function closePickingIfComplete(PickBatch $batch): bool
    {
        if ($batch->items()->whereRaw('picked_quantity + short_quantity < quantity')->exists()) {
            return false;
        }

        if (! $batch->items()->where('picked_quantity', '>', 0)->exists()) {
            // Semuanya kurang: tidak ada yang bisa disortir; biar orang memutuskan.
            return false;
        }

        $batch->forceFill(['status' => PickBatch::STATUS_SORTING, 'picked_at' => now()])->save();

        return true;
    }

    /* ----------------------------------------------------------- sortir -- */

    /**
     * Scan barang di meja sortir: sistem menyebut slot pesanan yang
     * membutuhkannya (slot terkecil = paling mendesak lebih dulu).
     *
     * @return array<string, mixed>
     */
    public function scanSort(PickBatch $batch, string $code, int $quantity = 1, ?User $user = null): array
    {
        $this->guard($batch, PickBatch::STATUS_SORTING, 'Sortir dimulai setelah tahap ambil selesai.');

        if ($quantity < 1) {
            throw ValidationException::withMessages(['code' => 'Jumlah minimal 1.']);
        }

        $product = Product::findByCode($code);

        if (! $product) {
            throw ValidationException::withMessages(['code' => "Kode {$code} tidak dikenali sebagai barcode maupun SKU barang."]);
        }

        if ($product->isBundle()) {
            throw ValidationException::withMessages(['code' => "{$product->sku} adalah paket · scan barang isinya satu per satu"]);
        }

        return DB::transaction(function () use ($batch, $product, $quantity, $user) {
            $lines = PickBatchLine::query()
                ->where('pick_batch_id', $batch->id)
                ->where('product_id', $product->id)
                ->with('order.shipmentOrder.outbound')
                ->lockForUpdate()
                ->get();

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['code' => "{$product->name} (SKU {$product->sku}) tidak ada di gelombang ini · sisihkan."]);
            }

            $picked = (int) $batch->items()->where('product_id', $product->id)->sum('picked_quantity');
            $available = $picked - (int) $lines->sum('sorted_quantity');

            if ($available < $quantity) {
                throw ValidationException::withMessages([
                    'code' => $available <= 0
                        ? "Semua {$product->sku} yang diambil ({$picked}) sudah dibagi · barang ini lebih, kembalikan ke rak"
                        : "{$product->sku} tinggal {$available} yang belum dibagi · tidak bisa +{$quantity}",
                ]);
            }

            $open = $lines
                ->filter(fn (PickBatchLine $line) => $line->remaining() > 0 && $this->sortable($line->order))
                ->sortBy(fn (PickBatchLine $line) => $line->order->slot)
                ->values();

            if ($open->isEmpty()) {
                $cancelled = $lines->contains(fn (PickBatchLine $line) => $line->remaining() > 0 && $line->order->shipmentOrder?->isCancelled());

                throw ValidationException::withMessages([
                    'code' => $cancelled
                        ? "Pesanan untuk {$product->sku} dibatalkan · sisihkan, kembalikan ke rak"
                        : "{$product->sku} sudah lengkap di semua pesanan · kembalikan ke rak",
                ]);
            }

            $line = $open->first();

            if ($quantity > $line->remaining()) {
                throw ValidationException::withMessages([
                    'code' => "Slot {$line->order->slot} hanya butuh {$line->remaining()} {$product->sku} lagi · scan satu per satu",
                ]);
            }

            $applied = PickBatchLine::query()->whereKey($line->id)
                ->whereRaw('sorted_quantity + ? <= quantity', [$quantity])
                ->increment('sorted_quantity', $quantity);

            if ($applied === 0) {
                throw ValidationException::withMessages(['code' => "{$product->sku} sudah lengkap di slot {$line->order->slot} · scan ganda diabaikan"]);
            }

            $line->sorted_quantity += $quantity;
            $order = $line->order;
            $orderComplete = ! PickBatchLine::query()
                ->where('pick_batch_order_id', $order->id)
                ->whereColumn('sorted_quantity', '<', 'quantity')
                ->exists();

            if ($orderComplete) {
                $order->forceFill(['sorted_at' => now()])->save();
            }

            if ($batch->sorter_id === null && $user) {
                $batch->forceFill(['sorter_id' => $user->id])->save();
            }

            $finished = $orderComplete && $this->closeSortingIfComplete($batch);
            $shipment = $order->shipmentOrder;

            return [
                'slot' => $order->slot,
                'tracking_number' => $shipment?->tracking_number,
                'marketplace' => $shipment?->marketplace,
                'sku' => $product->sku,
                'message' => "Slot {$order->slot} · ".($quantity > 1 ? "+{$quantity} " : '')."{$product->sku} · {$line->sorted_quantity}/{$line->quantity}"
                    .($orderComplete ? ' · pesanan lengkap, siap QC Kemas' : ''),
                'order_complete' => $orderComplete,
                'batch_done' => $finished,
            ];
        });
    }

    /** Pesanan masih boleh menerima barang: belum batal dan belum dikirim. */
    protected function sortable(PickBatchOrder $order): bool
    {
        $shipment = $order->shipmentOrder;

        return $order->sorted_at === null
            && $shipment !== null
            && ! $shipment->isCancelled()
            && ! $shipment->outbound?->isPosted();
    }

    /**
     * Gelombang selesai sendiri bila semua pesanan yang masih berlaku sudah
     * tersortir dan tidak ada barang sisa di meja sortir.
     */
    protected function closeSortingIfComplete(PickBatch $batch): bool
    {
        $orders = $batch->orders()->with('shipmentOrder.outbound')->get();

        if ($orders->contains(fn (PickBatchOrder $order) => $this->sortable($order))) {
            return false;
        }

        if ($this->leftovers($batch)->isNotEmpty()) {
            return false;
        }

        $batch->forceFill(['status' => PickBatch::STATUS_DONE, 'completed_at' => now()])->save();

        return true;
    }

    /** Tutup gelombang. Pesanan yang belum tersortir kembali bisa dikemas biasa atau masuk gelombang lain. */
    public function finish(PickBatch $batch): void
    {
        $this->guard($batch, PickBatch::STATUS_SORTING, 'Gelombang baru bisa diselesaikan setelah tahap ambil.');

        $batch->forceFill(['status' => PickBatch::STATUS_DONE, 'completed_at' => now()])->save();
    }

    public function cancel(PickBatch $batch): void
    {
        if (! $batch->isActive()) {
            throw ValidationException::withMessages(['batch' => 'Gelombang ini sudah selesai atau dibatalkan.']);
        }

        $batch->forceFill(['status' => PickBatch::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
    }

    /* ---------------------------------------------------------- ringkas -- */

    /**
     * Barang yang sudah diambil tetapi tidak dibutuhkan slot mana pun
     * (pesanan batal, pesanan ditutup sebelum lengkap): kembalikan ke rak.
     *
     * @return Collection<int, array{product_id: int, quantity: int, locations: string}>
     */
    public function leftovers(PickBatch $batch): Collection
    {
        $picked = $batch->items()->toBase()
            ->selectRaw('product_id, SUM(picked_quantity) as picked')
            ->groupBy('product_id')
            ->pluck('picked', 'product_id');
        // Yang sudah masuk slot, ditambah yang masih ditunggu pesanan yang
        // berlaku (belum batal/terkirim): keduanya bukan sisa.
        $claimed = [];
        $open = $batch->isActive();

        foreach ($batch->lines()->with('order.shipmentOrder.outbound')->get() as $line) {
            $keep = $line->sorted_quantity + ($open && $this->sortable($line->order) ? $line->remaining() : 0);
            $claimed[$line->product_id] = ($claimed[$line->product_id] ?? 0) + $keep;
        }
        $codes = $batch->items()->where('picked_quantity', '>', 0)->get(['product_id', 'location_code'])->groupBy('product_id');

        return $picked
            ->map(fn ($qty, $productId) => [
                'product_id' => (int) $productId,
                'quantity' => (int) $qty - (int) ($claimed[$productId] ?? 0),
                'locations' => $codes->get($productId, collect())->pluck('location_code')->filter()->unique()->implode(', '),
            ])
            ->filter(fn (array $row) => $row['quantity'] > 0)
            ->values();
    }

    /** @return array<string, int> */
    public function progress(PickBatch $batch): array
    {
        $items = $batch->items()->toBase()
            ->selectRaw('COUNT(*) as lines, COALESCE(SUM(quantity), 0) as quantity, COALESCE(SUM(picked_quantity), 0) as picked, COALESCE(SUM(short_quantity), 0) as short')
            ->selectRaw('SUM(CASE WHEN picked_quantity + short_quantity >= quantity THEN 1 ELSE 0 END) as lines_done')
            ->first();
        $lines = $batch->lines()->toBase()
            ->selectRaw('COALESCE(SUM(quantity), 0) as quantity, COALESCE(SUM(sorted_quantity), 0) as sorted')
            ->first();
        $orders = $batch->orders()->count();

        return [
            'lines' => (int) $items->lines,
            'lines_done' => (int) $items->lines_done,
            'quantity' => (int) $items->quantity,
            'picked' => (int) $items->picked,
            'short' => (int) $items->short,
            'orders' => $orders,
            'orders_sorted' => $batch->orders()->whereNotNull('sorted_at')->count(),
            'orders_cancelled' => $batch->orders()->whereHas('shipmentOrder', fn (Builder $q) => $q->whereNotNull('cancelled_at'))->count(),
            'sort_quantity' => (int) $lines->quantity,
            'sorted' => (int) $lines->sorted,
        ];
    }

    /**
     * Slot sortir resi ini di gelombang terakhirnya, untuk QC Kemas.
     *
     * @return array{code: string, slot: int, sorted: bool, batch_id: int}|null
     */
    public function slotFor(ShipmentOrder $order): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $row = PickBatchOrder::query()
            ->where('shipment_order_id', $order->id)
            ->whereHas('batch', fn (Builder $b) => $b->where('status', '!=', PickBatch::STATUS_CANCELLED))
            ->with('batch:id,code')
            ->latest('id')
            ->first();

        return $row ? [
            'batch_id' => (int) $row->pick_batch_id,
            'code' => $row->batch->code,
            'slot' => $row->slot,
            'sorted' => $row->isSorted(),
        ] : null;
    }

    /**
     * Jumlah tersortir per barang untuk resi yang lengkap disortir, bila
     * setelan "barang hasil sortir langsung tercentang" menyala.
     *
     * @return array<int, int> product_id => unit
     */
    public function sortedQuantities(ShipmentOrder $order): array
    {
        if (! self::enabled() || ! module_setting(Picking::SORTED_COUNTS_AS_SCANNED)) {
            return [];
        }

        $row = PickBatchOrder::query()
            ->where('shipment_order_id', $order->id)
            ->whereNotNull('sorted_at')
            ->whereHas('batch', fn (Builder $b) => $b->where('status', '!=', PickBatch::STATUS_CANCELLED))
            ->with('lines')
            ->latest('id')
            ->first();

        return $row ? $row->lines->mapWithKeys(fn (PickBatchLine $line) => [(int) $line->product_id => (int) $line->sorted_quantity])->all() : [];
    }

    protected function guard(PickBatch $batch, string $status, string $message): void
    {
        $batch->refresh();

        if ($batch->status !== $status) {
            throw ValidationException::withMessages(['code' => $message]);
        }
    }
}
