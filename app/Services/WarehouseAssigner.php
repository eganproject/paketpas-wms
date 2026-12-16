<?php

namespace App\Services;

use App\Models\ChannelOrder;
use App\Models\ChannelAccount;
use App\Models\Outbound;
use App\Models\ProductBundleItem;
use App\Models\ShipmentOrder;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Tenancy\TenantDB;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Memilih gudang pengirim tiap pesanan gudang.
 *
 * Otomatis (saat pesanan masuk):
 *  1. modul Multi Gudang tertutup atau hanya satu gudang: gudang default;
 *  2. toko yang sumber stoknya satu gudang: gudang itu;
 *  3. selain itu gudang aktif pertama (default dulu, lalu urut nama) yang
 *     sisa stoknya cukup untuk SELURUH isi pesanan (paket dipecah ke
 *     isinya); sisa = saldo gudang − dokumen keluar belum diproses −
 *     pesanan lain di gudang itu yang belum punya dokumen;
 *  4. tidak ada yang cukup: gudang default (paket menunggu stok / dipindah
 *     manual).
 *
 * Manual: ShipmentOrder bisa dipindah gudang selama dokumen kirimnya belum
 * diproses (reassign).
 */
class WarehouseAssigner
{
    public function pick(ShipmentOrder $order, ?ChannelAccount $account = null): int
    {
        $defaultId = Warehouse::defaultId();

        if (! Warehouse::moduleEnabled()) {
            return $defaultId;
        }

        if ($account && $account->stock_warehouse_id
            && Warehouse::query()->active()->whereKey($account->stock_warehouse_id)->exists()) {
            return (int) $account->stock_warehouse_id;
        }

        // Klien bisa mematikan pilihan otomatis (Pengaturan Modul): semua
        // pesanan ke gudang default, dipindah manual bila perlu.
        if (! module_setting('warehouses.auto_assign')) {
            return $defaultId;
        }

        $candidates = Warehouse::query()->active()->ordered()->pluck('id');

        if ($candidates->count() < 2) {
            return $defaultId;
        }

        $needed = $this->neededUnits($order);

        if ($needed->isEmpty()) {
            return $defaultId;
        }

        foreach ($candidates as $warehouseId) {
            $free = $this->freeUnits((int) $warehouseId, $needed->keys(), $order->id);

            if ($needed->every(fn (int $qty, int $productId) => ($free[$productId] ?? 0) >= $qty)) {
                return (int) $warehouseId;
            }
        }

        return $defaultId;
    }

    /**
     * Pindahkan pesanan ke gudang lain (manual). Dokumen kirim yang belum
     * diproses ikut pindah; yang sudah diproses tidak bisa.
     */
    public function reassign(ShipmentOrder $order, int $warehouseId): void
    {
        if (! Warehouse::query()->active()->whereKey($warehouseId)->exists()) {
            throw ValidationException::withMessages(['warehouse_id' => 'Gudang tidak ditemukan atau tidak aktif.']);
        }

        $outbounds = $order->outbounds()->get();

        if ($outbounds->contains(fn (Outbound $o) => $o->isPosted())) {
            throw ValidationException::withMessages([
                'warehouse_id' => "Paket {$order->tracking_number} sudah dikirim, gudangnya tidak bisa diubah.",
            ]);
        }

        $order->forceFill(['warehouse_id' => $warehouseId])->save();

        foreach ($outbounds as $outbound) {
            $outbound->forceFill(['warehouse_id' => $warehouseId])->save();
        }

        // Tahanan stok per gudang berubah: toko bersumber gudang dihitung ulang.
        app(\App\Channels\ChannelStockNotifier::class)->productsChanged(
            $order->items()->whereNotNull('product_id')->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
        );
    }

    /** @return Collection<int, int> product_id (barang biasa) => unit */
    private function neededUnits(ShipmentOrder $order): Collection
    {
        $lines = $order->items()->whereNotNull('product_id')->get(['product_id', 'quantity']);
        $recipes = ProductBundleItem::query()
            ->whereIn('bundle_id', $lines->pluck('product_id')->unique())
            ->get()
            ->groupBy('bundle_id');
        $needed = [];

        foreach ($lines as $line) {
            $parts = $recipes->get($line->product_id);
            $pairs = $parts
                ? $parts->map(fn ($p) => [(int) $p->component_id, (int) $line->quantity * (int) $p->quantity])
                : collect([[(int) $line->product_id, (int) $line->quantity]]);

            foreach ($pairs as [$id, $qty]) {
                $needed[$id] = ($needed[$id] ?? 0) + $qty;
            }
        }

        return collect($needed);
    }

    /**
     * Sisa stok satu gudang yang belum dijanjikan.
     *
     * @param  Collection<int, int>  $productIds
     * @return array<int, int>
     */
    private function freeUnits(int $warehouseId, Collection $productIds, ?int $exceptOrderId): array
    {
        $stock = WarehouseStock::goodIn($warehouseId, $productIds);

        $committed = Outbound::committedLines()
            ->where('o.warehouse_id', $warehouseId)
            ->whereIn('oi.product_id', $productIds->all())
            ->groupBy('oi.product_id')
            ->select('oi.product_id')
            ->selectRaw('SUM(oi.quantity) as qty')
            ->pluck('qty', 'oi.product_id');

        // Pesanan lain di gudang ini yang belum punya dokumen kirim (paket
        // belum dipecah: cukup untuk pesanan barang biasa, yang paling umum).
        $waiting = TenantDB::table('shipment_order_items as soi')
            ->join('shipment_orders as so', 'so.id', '=', 'soi.shipment_order_id')
            ->where('so.tenant_id', TenantDB::id())
            ->join('channel_orders as co', 'co.shipment_order_id', '=', 'so.id')
            ->whereIn('co.status', [ChannelOrder::STATUS_TO_SHIP, ChannelOrder::STATUS_SHIPPED])
            ->where('so.warehouse_id', $warehouseId)
            ->whereNull('so.cancelled_at')
            ->when($exceptOrderId, fn ($q) => $q->where('so.id', '!=', $exceptOrderId))
            ->whereIn('soi.product_id', $productIds->all())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('outbounds as o')->whereColumn('o.shipment_order_id', 'so.id'))
            ->groupBy('soi.product_id')
            ->select('soi.product_id')
            ->selectRaw('SUM(soi.quantity) as qty')
            ->pluck('qty', 'soi.product_id');

        $free = [];

        foreach ($productIds as $id) {
            $free[$id] = (int) ($stock[$id] ?? 0) - (int) ($committed[$id] ?? 0) - (int) ($waiting[$id] ?? 0);
        }

        return $free;
    }
}
