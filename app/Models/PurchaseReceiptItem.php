<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReceiptItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['purchase_order_item_id', 'quantity', 'unit_price'];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price' => 'float',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class, 'purchase_receipt_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['amount' => round($this->quantity * $this->unit_price, 2)];
    }
}
