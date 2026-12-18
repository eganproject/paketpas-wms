<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pesanan marketplace dalam bentuk seragam untuk semua channel. */
class ChannelOrder extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_TO_SHIP = 'to_ship';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_RETURNED = 'returned';

    /**
     * Status marketplace yang belum dikenal Paketpas. Pesanan baru berstatus
     * asing tetap menahan stok (lebih aman daripada oversell) tetapi tidak
     * masuk gudang, dan ditandai supaya kelihatan. Pesanan lama yang mendapat
     * status asing tetap memakai status terakhirnya (ChannelOrderIngestor).
     */
    public const STATUS_UNKNOWN = 'unknown';

    public const STATUSES = [
        self::STATUS_UNPAID, self::STATUS_TO_SHIP, self::STATUS_SHIPPED, self::STATUS_DELIVERED,
        self::STATUS_COMPLETED, self::STATUS_CANCELLED, self::STATUS_RETURNED, self::STATUS_UNKNOWN,
    ];

    /** Pesanan yang masih menahan stok bila belum punya dokumen gudang. */
    public const RESERVING_STATUSES = [self::STATUS_UNPAID, self::STATUS_TO_SHIP, self::STATUS_UNKNOWN];

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'shipment_order_id' => ShipmentOrder::class,
    ];

    protected $fillable = [
        'channel_account_id', 'external_order_id', 'status', 'external_status', 'buyer_name', 'currency',
        'subtotal_amount', 'shipping_fee', 'total_amount', 'courier', 'tracking_number',
        'ordered_at', 'paid_at', 'ship_by_at', 'external_updated_at', 'shipment_order_id',
        'sync_error', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_amount' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'ordered_at' => 'datetime',
            'paid_at' => 'datetime',
            'ship_by_at' => 'datetime',
            'external_updated_at' => 'datetime',
            'synced_at' => 'datetime',
            'shipping_arranged_at' => 'datetime',
            'label_fetched_at' => 'datetime',
            'fee_amount' => 'decimal:2',
            'shipping_cost_amount' => 'decimal:2',
            'settlement_amount' => 'decimal:2',
            'finance_breakdown' => 'array',
            'finance_synced_at' => 'datetime',
            'manual_fee_amount' => 'decimal:2',
            'manual_shipping_cost' => 'decimal:2',
            'manual_other_cost' => 'decimal:2',
            'manual_voucher_amount' => 'decimal:2',
            'manual_updated_at' => 'datetime',
            'payout_amount' => 'decimal:2',
            'payout_released_at' => 'datetime',
            'recon_resolved_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ChannelOrderItem::class)->orderBy('id');
    }

    public function shipmentOrder(): BelongsTo
    {
        return $this->belongsTo(ShipmentOrder::class);
    }
}
