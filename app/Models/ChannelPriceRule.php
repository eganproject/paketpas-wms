<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aturan harga satu tingkat: bawaan tenant, satu channel, atau satu toko.
 * Toko mengalahkan channel, channel mengalahkan bawaan. Margin minimum yang
 * kosong ikut tingkat di atasnya.
 */
class ChannelPriceRule extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const SCOPE_DEFAULT = 'default';

    public const ROUNDING_MODES = ['up', 'nearest', 'down'];

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
    ];

    protected $fillable = [
        'scope_key', 'channel', 'channel_account_id', 'markup_percent', 'markup_amount',
        'rounding_step', 'rounding_mode', 'min_margin_percent',
    ];

    protected $attributes = [
        'markup_percent' => 0,
        'markup_amount' => 0,
        'rounding_step' => 0,
        'rounding_mode' => 'up',
    ];

    protected function casts(): array
    {
        return [
            'markup_percent' => 'decimal:2',
            'markup_amount' => 'decimal:2',
            'rounding_step' => 'integer',
            'min_margin_percent' => 'decimal:2',
        ];
    }

    public static function channelKey(string $channel): string
    {
        return 'channel:'.$channel;
    }

    public static function accountKey(ChannelAccount|int $account): string
    {
        return 'account:'.($account instanceof ChannelAccount ? $account->id : $account);
    }

    /** Atribut tingkat dari kuncinya (channel / toko). */
    public static function attributesFor(string $scopeKey): array
    {
        if (str_starts_with($scopeKey, 'account:')) {
            $account = ChannelAccount::query()->findOrFail((int) substr($scopeKey, 8));

            return ['scope_key' => $scopeKey, 'channel' => $account->channel, 'channel_account_id' => $account->id];
        }

        if (str_starts_with($scopeKey, 'channel:')) {
            return ['scope_key' => $scopeKey, 'channel' => substr($scopeKey, 8), 'channel_account_id' => null];
        }

        return ['scope_key' => self::SCOPE_DEFAULT, 'channel' => null, 'channel_account_id' => null];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }
}
