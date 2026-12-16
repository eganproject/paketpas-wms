<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saldo satu bahan baku di satu gudang. Hanya App\Inventory\MaterialStock
 * yang menulisnya; materials.stock selalu jumlah semua gudang.
 */
class MaterialWarehouseStock extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $table = 'material_stocks';

    protected $fillable = ['warehouse_id', 'material_id', 'stock'];

    protected function casts(): array
    {
        return ['stock' => 'float'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * Saldo per gudang untuk sekumpulan bahan. Selisih terhadap
     * materials.stock (mis. data yang ditulis di luar MaterialStock)
     * dianggap milik gudang default, sama seperti barang jadi.
     *
     * @param  iterable<int>  $materialIds
     * @return array<int, array<int, float>> material_id => warehouse_id => saldo
     */
    public static function breakdown(iterable $materialIds): array
    {
        $ids = collect($materialIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $defaultId = Warehouse::defaultId();
        $result = [];

        foreach (static::query()->toBase()->whereIn('material_id', $ids)->get(['material_id', 'warehouse_id', 'stock']) as $row) {
            $result[(int) $row->material_id][(int) $row->warehouse_id] = (float) $row->stock;
        }

        foreach (Material::query()->whereKey($ids)->toBase()->get(['id', 'stock']) as $material) {
            $rows = $result[(int) $material->id] ?? [];
            $drift = round((float) $material->stock - array_sum($rows), 3);

            if (abs($drift) > 0.0005) {
                $rows[$defaultId] = round(($rows[$defaultId] ?? 0) + $drift, 3);
            }

            $result[(int) $material->id] = $rows;
        }

        return $result;
    }
}
