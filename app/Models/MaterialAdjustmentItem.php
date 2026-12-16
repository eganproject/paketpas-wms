<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialAdjustmentItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['material_id', 'direction', 'quantity', 'unit_cost', 'note'];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_cost' => 'float',
        ];
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(MaterialAdjustment::class, 'material_adjustment_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
