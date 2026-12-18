<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Barang yang diklaim beserta nilai per barang. */
class MarketplaceClaimItem extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    protected static array $tenantReferences = [
        'product_id' => Product::class,
    ];

    protected $fillable = ['marketplace_claim_id', 'product_id', 'description', 'quantity', 'unit_value'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_value' => 'decimal:2',
        ];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(MarketplaceClaim::class, 'marketplace_claim_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
