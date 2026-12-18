<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Satu pesanan di gelombang picking, dengan nomor slot sortirnya. */
class PickBatchOrder extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['pick_batch_id', 'shipment_order_id', 'slot', 'sorted_at'];

    protected function casts(): array
    {
        return ['slot' => 'integer', 'sorted_at' => 'datetime'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PickBatch::class, 'pick_batch_id');
    }

    public function shipmentOrder(): BelongsTo
    {
        return $this->belongsTo(ShipmentOrder::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PickBatchLine::class);
    }

    public function isSorted(): bool
    {
        return $this->sorted_at !== null;
    }
}
