<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Produk/varian di marketplace dan SKU internal pasangannya.
 *
 * channel_price/channel_stock hanya keadaan terakhir yang terbaca dari
 * marketplace. Aturan harga per channel ada di channel_price_rules/
 * channel_price_overrides; price_pushed adalah harga terakhir yang
 * berhasil dikirim Paketpas.
 */
class ChannelListing extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const MATCH_AUTO = 'auto';

    public const MATCH_MANUAL = 'manual';

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'product_id' => Product::class,
    ];

    protected $fillable = [
        'channel_account_id', 'external_product_id', 'external_variant_id', 'external_sku',
        'title', 'variant_name', 'product_id', 'match_type', 'channel_price', 'channel_stock',
        'channel_status', 'image_url', 'last_seen_at', 'removed_at',
    ];

    protected $attributes = ['external_variant_id' => ''];

    protected function casts(): array
    {
        return [
            'channel_price' => 'decimal:2',
            'channel_stock' => 'integer',
            'stock_pushed' => 'integer',
            'stock_pushed_at' => 'datetime',
            'price_pushed' => 'decimal:2',
            'price_pushed_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeMapped(Builder $query): Builder
    {
        return $query->whereNotNull('product_id');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }
}
