<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Harga tetap satu SKU di satu toko; mengalahkan aturan markup. */
class ChannelPriceOverride extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'product_id' => Product::class,
    ];

    protected $fillable = ['channel_account_id', 'product_id', 'price'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
