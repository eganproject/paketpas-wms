<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Isi satu pesanan di gelombang (barang nyata, paket sudah dipecah). */
class PickBatchLine extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['pick_batch_id', 'pick_batch_order_id', 'product_id', 'quantity', 'sorted_quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'sorted_quantity' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PickBatchOrder::class, 'pick_batch_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function remaining(): int
    {
        return max(0, $this->quantity - $this->sorted_quantity);
    }
}
