<?php

namespace App\Models\Concerns;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dokumen yang menggerakkan stok di satu gudang.
 *
 * Dokumen yang dibuat tanpa gudang (aplikasi HP lama, tes, data lama)
 * otomatis memakai gudang default tenant.
 */
trait BelongsToWarehouse
{
    public static function bootBelongsToWarehouse(): void
    {
        static::creating(function ($model) {
            if ($model->getAttribute('warehouse_id') === null) {
                $model->setAttribute('warehouse_id', Warehouse::defaultId());
            }
        });
    }

    public function initializeBelongsToWarehouse(): void
    {
        $this->mergeFillable(['warehouse_id']);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** Gudang dokumen ini, default bila kosong. */
    public function warehouseId(): int
    {
        return (int) ($this->getAttribute('warehouse_id') ?: Warehouse::defaultId());
    }

    public function scopeInWarehouse(Builder $query, $warehouseId): Builder
    {
        return $query->when(
            filled($warehouseId) && (int) $warehouseId > 0,
            fn (Builder $q) => $q->where($q->qualifyColumn('warehouse_id'), (int) $warehouseId),
        );
    }
}
