<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Push marketplace yang sudah diterima dan menunggu/selesai diproses. */
class ChannelWebhookEvent extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;
    use MassPrunable;

    protected static array $tenantReferences = ['channel_account_id' => ChannelAccount::class];

    protected $fillable = [
        'channel_account_id', 'event_type', 'external_order_id', 'payload', 'fingerprint',
        'status', 'attempts', 'error', 'processed_at',
    ];

    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    protected function casts(): array
    {
        return ['payload' => 'array', 'attempts' => 'integer', 'processed_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function prunable(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class)
            ->whereIn('status', ['processed', 'ignored'])
            ->where('created_at', '<', now()->subDays((int) config('channels.retention_days', 30)));
    }
}
