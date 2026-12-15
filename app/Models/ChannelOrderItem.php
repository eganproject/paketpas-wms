<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelOrderItem extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    protected static array $tenantReferences = [
        'channel_order_id' => ChannelOrder::class,
        'channel_listing_id' => ChannelListing::class,
        'product_id' => Product::class,
    ];

    protected $fillable = [
        'channel_order_id', 'channel_listing_id', 'external_item_id', 'external_product_id',
        'external_variant_id', 'external_sku', 'name', 'quantity', 'unit_price', 'discount_amount', 'product_id', 'unit_cost',
    ];

    protected $attributes = ['external_variant_id' => ''];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'unit_cost' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ChannelOrder::class, 'channel_order_id');
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(ChannelListing::class, 'channel_listing_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
