<?php

namespace App\Models;

use App\Channels\Data\CredentialSet;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu toko marketplace milik klien.
 *
 * Token toko ada di kolom credentials, terenkripsi dengan APP_KEY. Kolom itu
 * tidak bisa diisi lewat create()/fill() (pakai storeCredentials()), tidak
 * ikut toArray()/JSON, dan tidak tampil di dump model (atribut mentahnya
 * hanya teks terenkripsi).
 */
class ChannelAccount extends Model
{
    use BelongsToTenant;

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_DISCONNECTED = 'disconnected';

    protected $fillable = [
        'channel', 'environment', 'external_shop_id', 'name', 'region', 'status',
        'settings', 'is_active', 'order_sync_enabled', 'stock_push_enabled',
        'stock_allocation_mode', 'stock_allocation_value', 'stock_warehouse_id',
    ];

    /** settings berisi pengenal teknis driver (open_id, shop_cipher), tidak untuk tampilan. */
    protected $hidden = ['credentials', 'settings'];

    protected $attributes = [
        'environment' => 'live',
        'status' => self::STATUS_CONNECTED,
        'is_active' => true,
        'order_sync_enabled' => true,
        'stock_push_enabled' => false,
        'price_push_enabled' => false,
        'consecutive_failures' => 0,
    ];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'is_active' => 'boolean',
            'order_sync_enabled' => 'boolean',
            'stock_push_enabled' => 'boolean',
            'price_push_enabled' => 'boolean',
            'consecutive_failures' => 'integer',
            'stock_allocation_value' => 'integer',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'orders_synced_until' => 'datetime',
            'returns_synced_until' => 'datetime',
            'last_order_poll_at' => 'datetime',
            'last_webhook_at' => 'datetime',
            'last_stock_push_at' => 'datetime',
            'last_full_stock_push_at' => 'datetime',
            'last_price_push_at' => 'datetime',
            'throttled_until' => 'datetime',
            'connected_at' => 'datetime',
        ];
    }

    public function listings(): HasMany
    {
        return $this->hasMany(ChannelListing::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(ChannelOrder::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(ChannelReturn::class);
    }

    public function syncRuns(): HasMany
    {
        return $this->hasMany(ChannelSyncRun::class);
    }

    /** Simpan token toko (terenkripsi) beserta masa berlakunya. */
    public function storeCredentials(CredentialSet $credentials): static
    {
        $this->forceFill([
            'credentials' => $credentials->secrets(),
            'access_token_expires_at' => $credentials->accessTokenExpiresAt,
            'refresh_token_expires_at' => $credentials->refreshTokenExpiresAt,
            'status' => self::STATUS_CONNECTED,
        ])->save();

        return $this;
    }

    /** Satu nilai rahasia, hanya untuk driver saat memanggil API. */
    public function credential(string $key): ?string
    {
        $value = ($this->credentials ?? [])[$key] ?? null;

        return $value === null ? null : (string) $value;
    }

    /** @return list<string> semua nilai rahasia, untuk disensor dari pesan galat */
    public function secretValues(): array
    {
        return array_values(array_filter(
            array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $this->credentials ?? []),
            fn (?string $v) => $v !== null && strlen($v) >= 6,
        ));
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? [])[$key] ?? $default;
    }

    public function isUsable(): bool
    {
        return $this->is_active && $this->status === self::STATUS_CONNECTED;
    }

    public function isThrottled(): bool
    {
        return $this->throttled_until !== null && $this->throttled_until->isFuture();
    }

    /**
     * Label untuk tampilan Next.js (sama dengan halaman Blade). Kolom yang
     * tidak ikut di-select (get(['id', 'name', ...])) dilewati.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $has = fn (string $key) => array_key_exists($key, $this->attributes);
        $out = [];

        if ($has('channel')) {
            $out['marketplace'] = \App\Http\Controllers\Admin\OrderController::marketplaceKey($this->channel);
            $out['channel_label'] = match ($this->channel) {
                'shopee' => 'Shopee',
                'tiktok_shop' => 'TikTok Shop',
                default => ucfirst((string) $this->channel),
            };
        }

        if ($has('environment')) {
            $out['environment_label'] = \App\Support\ChannelLabels::environment($this->environment);
        }

        if ($has('is_active') && $has('status')) {
            [$out['status_label'], $out['status_tone']] = match (true) {
                ! $this->is_active => ['Nonaktif', 'neutral'],
                $this->status === self::STATUS_EXPIRED => ['Perlu dihubungkan ulang', 'danger'],
                $this->status === self::STATUS_DISCONNECTED => ['Terputus', 'danger'],
                $has('throttled_until') && $this->isThrottled() => ['Istirahat sementara', 'warning'],
                default => ['Terhubung', 'success'],
            };
        }

        if ($has('throttled_until')) {
            $out['is_throttled'] = $this->isThrottled();
        }

        if ($has('stock_allocation_mode')) {
            $out['allocation_label'] = ChannelStockAllocation::describe($this->stock_allocation_mode, $has('stock_allocation_value') ? $this->stock_allocation_value : null);
        }

        return $out;
    }

    public function webhookAlive(): bool
    {
        return $this->last_webhook_at !== null
            && $this->last_webhook_at->gt(now()->subMinutes((int) config('channels.polling.webhook_alive_minutes', 30)));
    }

    /** Menit antar-polling pesanan: jarang bila webhook hidup. */
    public function orderPollMinutes(): int
    {
        return $this->webhookAlive()
            ? (int) config('channels.polling.orders_minutes_with_webhook', 30)
            : (int) config('channels.polling.orders_minutes_without_webhook', 10);
    }

    public function orderPollDue(): bool
    {
        return $this->last_order_poll_at === null
            || $this->last_order_poll_at->lte(now()->subMinutes($this->orderPollMinutes()));
    }

    public function fullStockPushDue(): bool
    {
        return $this->last_full_stock_push_at === null
            || $this->last_full_stock_push_at->lte(now()->subHours((int) config('channels.stock.full_push_hours', 24)));
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('status', self::STATUS_CONNECTED);
    }
}
