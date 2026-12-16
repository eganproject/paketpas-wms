<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderOutput extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['product_id', 'planned_quantity', 'good_quantity', 'reject_quantity', 'unit_cost', 'total_cost'];

    protected function casts(): array
    {
        return [
            'planned_quantity' => 'integer',
            'good_quantity' => 'integer',
            'reject_quantity' => 'integer',
            'unit_cost' => 'float',
            'total_cost' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
