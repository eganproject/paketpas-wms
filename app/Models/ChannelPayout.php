<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dana yang dicairkan marketplace ke saldo penjual untuk satu pesanan
 * (Shopee: escrow dilepas; TikTok: transaksi di statement). Satu pesanan
 * bisa punya beberapa baris (penyesuaian). Lihat docs/REKONSILIASI-DANA.md.
 */
class ChannelPayout extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'channel_order_id' => ChannelOrder::class,
    ];

    protected $fillable = ['channel_account_id', 'channel_order_id', 'external_order_id', 'reference', 'amount', 'released_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'released_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ChannelOrder::class, 'channel_order_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }
}
