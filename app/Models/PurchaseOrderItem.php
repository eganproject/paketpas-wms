<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const TYPE_MATERIAL = 'material';

    public const TYPE_PRODUCT = 'product';

    protected $fillable = ['item_type', 'material_id', 'product_id', 'unit', 'quantity', 'unit_price', 'note'];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'received_quantity' => 'float',
            'billed_quantity' => 'float',
            'unit_price' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isMaterial(): bool
    {
        return $this->item_type === self::TYPE_MATERIAL;
    }

    public function remainingQuantity(): float
    {
        return max(0, round($this->quantity - $this->received_quantity, 3));
    }

    public function unbilledQuantity(): float
    {
        return max(0, round($this->received_quantity - $this->billed_quantity, 3));
    }

    /** Nama untuk tampilan; butuh relasi material/product sudah dimuat. */
    public function itemName(): ?string
    {
        $relation = $this->isMaterial() ? 'material' : 'product';

        if (! $this->relationLoaded($relation)) {
            return null;
        }

        $item = $this->getRelation($relation);

        return $item ? trim(($item->code ?? $item->sku ?? '').' '.$item->name) : null;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'item_name' => $this->itemName(),
            'remaining_quantity' => $this->remainingQuantity(),
            'unbilled_quantity' => $this->unbilledQuantity(),
            'amount' => round($this->quantity * $this->unit_price, 2),
        ];
    }
}
