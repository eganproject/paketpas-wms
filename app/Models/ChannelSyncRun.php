<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riwayat satu jalannya sinkron. Kolom error selalu sudah disensor. */
class ChannelSyncRun extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;
    use MassPrunable;

    protected static array $tenantReferences = ['channel_account_id' => ChannelAccount::class];

    protected $fillable = [
        'channel_account_id', 'operation', 'trigger', 'status', 'items_count',
        'summary', 'error', 'started_at', 'finished_at', 'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'items_count' => 'integer',
            'duration_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    /** Pembersihan berjalan tanpa tenant aktif, jadi lintas tenant. */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class)
            ->where('created_at', '<', now()->subDays((int) config('channels.retention_days', 30)));
    }
}
