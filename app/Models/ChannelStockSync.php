<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu catatan kirim (push) atau baca (pull) stok untuk satu listing. */
class ChannelStockSync extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;
    use MassPrunable;

    public const UPDATED_AT = null;

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'channel_listing_id' => ChannelListing::class,
        'channel_sync_run_id' => ChannelSyncRun::class,
    ];

    protected $fillable = [
        'channel_account_id', 'channel_listing_id', 'channel_sync_run_id', 'direction',
        'quantity', 'previous_quantity', 'status', 'error',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'previous_quantity' => 'integer'];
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
