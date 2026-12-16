<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu perubahan harga: harga dasar, harga tetap per toko, atau aturan.
 * Tidak dihapus otomatis; inilah jejak siapa mengubah apa dan kapan.
 */
class ChannelPriceChange extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const UPDATED_AT = null;

    protected static array $tenantReferences = [
        'product_id' => Product::class,
        'channel_account_id' => ChannelAccount::class,
    ];

    protected $fillable = [
        'user_id', 'product_id', 'channel_account_id', 'scope_key', 'field', 'old_value', 'new_value',
    ];

    public const FIELD_LABELS = [
        'base_price' => 'Harga dasar',
        'override' => 'Harga tetap toko',
        'markup_percent' => 'Markup %',
        'markup_amount' => 'Markup nominal',
        'rounding_step' => 'Kelipatan pembulatan',
        'rounding_mode' => 'Arah pembulatan',
        'min_margin_percent' => 'Margin minimum %',
        'price_push_enabled' => 'Kirim harga',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['field_label' => $this->fieldLabel()];
    }

    public function fieldLabel(): string
    {
        return self::FIELD_LABELS[$this->field] ?? $this->field;
    }
}
