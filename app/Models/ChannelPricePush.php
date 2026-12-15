<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu catatan kirim harga untuk satu listing: terkirim, ditolak
 * marketplace, atau ditahan karena di bawah batas bawah (tidak dikirim).
 * Batas bawah sendiri tidak disimpan: ia memperlihatkan HPP.
 */
class ChannelPricePush extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;
    use MassPrunable;

    public const UPDATED_AT = null;

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REJECTED = 'rejected';

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'channel_listing_id' => ChannelListing::class,
        'channel_sync_run_id' => ChannelSyncRun::class,
    ];

    protected $fillable = [
        'channel_account_id', 'channel_listing_id', 'channel_sync_run_id',
        'price', 'previous_price', 'status', 'error',
    ];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'previous_price' => 'decimal:2'];
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(ChannelListing::class, 'channel_listing_id');
    }

    public function prunable(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class)
            ->where('created_at', '<', now()->subDays((int) config('channels.retention_days', 30)));
    }
}
