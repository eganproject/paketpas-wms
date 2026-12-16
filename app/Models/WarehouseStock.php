<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Saldo satu barang di satu gudang. Hanya StockService yang menulisnya.
 */
class WarehouseStock extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['warehouse_id', 'product_id', 'stock', 'damaged_stock'];

    protected function casts(): array
    {
        return [
            'stock' => 'integer',
            'damaged_stock' => 'integer',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Saldo per gudang untuk sekumpulan barang, dalam dua kueri.
     *
     * products.stock adalah total yang selalu benar. Bila jumlah per gudang
     * berbeda dari total (saldo yang ditulis langsung ke products tanpa
     * StockService, mis. data lama), selisihnya dianggap milik gudang
     * default — sama seperti yang dilakukan StockService saat barang itu
     * bergerak berikutnya.
     *
     * @param  iterable<int>|Collection<int, int>|null  $productIds  null = semua barang
     * @return array<int, array<int, array{stock: int, damaged_stock: int}>> product_id => warehouse_id => saldo
     */
    public static function breakdown($productIds, ?int $defaultId = null): array
    {
        $all = $productIds === null;
        $ids = $all ? collect() : collect($productIds)->map(fn ($id) => (int) $id)->unique()->values();

        if (! $all && $ids->isEmpty()) {
            return [];
        }

        $defaultId ??= Warehouse::defaultId();
        $result = [];

        $rows = static::query()->toBase()
            ->when(! $all, fn ($q) => $q->whereIn('product_id', $ids))
            ->get(['product_id', 'warehouse_id', 'stock', 'damaged_stock']);

        foreach ($rows as $row) {
            $result[(int) $row->product_id][(int) $row->warehouse_id] = ['stock' => (int) $row->stock, 'damaged_stock' => (int) $row->damaged_stock];
        }

        $totals = Product::query()->when(! $all, fn ($q) => $q->whereKey($ids))->toBase()->get(['id', 'stock', 'damaged_stock']);

        foreach ($totals as $product) {
            $product->id = (int) $product->id;
            $rows = $result[$product->id] ?? [];
            $driftGood = (int) $product->stock - array_sum(array_column($rows, 'stock'));
            $driftDamaged = (int) $product->damaged_stock - array_sum(array_column($rows, 'damaged_stock'));

            if ($driftGood !== 0 || $driftDamaged !== 0) {
                $rows[$defaultId] ??= ['stock' => 0, 'damaged_stock' => 0];
                $rows[$defaultId]['stock'] += $driftGood;
                $rows[$defaultId]['damaged_stock'] += $driftDamaged;
            }

            $result[$product->id] = $rows;
        }

        return $result;
    }

    /**
     * Saldo layak jual satu barang yang sudah dimuat di satu gudang, dengan
     * satu kueri (kueri kedua hanya bila ada selisih saldo lama).
     */
    public static function goodFor(Product $product, int $warehouseId): int
    {
        $rows = static::query()->where('product_id', $product->id)->get(['warehouse_id', 'stock']);
        $mine = (int) ($rows->firstWhere('warehouse_id', $warehouseId)?->stock ?? 0);
        $drift = (int) $product->stock - (int) $rows->sum('stock');

        return $drift !== 0 && $warehouseId === Warehouse::defaultId() ? $mine + $drift : $mine;
    }

    /**
     * Saldo layak jual satu gudang untuk sekumpulan barang.
     *
     * @return array<int, int> product_id => unit
     */
    public static function goodIn(int $warehouseId, $productIds): array
    {
        $out = [];

        foreach (static::breakdown($productIds) as $productId => $rows) {
            $out[$productId] = (int) ($rows[$warehouseId]['stock'] ?? 0);
        }

        return $out;
    }
}
