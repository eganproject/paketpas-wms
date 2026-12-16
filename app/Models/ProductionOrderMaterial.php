<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderMaterial extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['material_id', 'planned_quantity', 'issued_quantity', 'returned_quantity', 'scrap_quantity', 'issued_cost', 'returned_cost'];

    protected function casts(): array
    {
        return [
            'planned_quantity' => 'float',
            'issued_quantity' => 'float',
            'returned_quantity' => 'float',
            'scrap_quantity' => 'float',
            'issued_cost' => 'float',
            'returned_cost' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /** Bahan yang benar-benar terpakai (termasuk scrap). */
    public function consumedQuantity(): float
    {
        return max(0, round($this->issued_quantity - $this->returned_quantity, 3));
    }

    public function consumedCost(): float
    {
        return round($this->issued_cost - $this->returned_cost, 2);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'consumed_quantity' => $this->consumedQuantity(),
            'consumed_cost' => $this->consumedCost(),
            'variance_quantity' => round($this->consumedQuantity() - $this->planned_quantity, 3),
        ];
    }
}
