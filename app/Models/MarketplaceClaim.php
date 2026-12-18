<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Klaim ke marketplace atau kurir: retur yang tidak kembali, retur yang
 * kembali rusak/tidak sesuai, paket hilang atau rusak di perjalanan.
 * Lihat docs/KLAIM.md.
 */
class MarketplaceClaim extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;
    use GeneratesDocumentCode;

    public const TYPE_RETURN_NOT_RECEIVED = 'return_not_received';

    public const TYPE_RETURN_DAMAGED = 'return_damaged';

    public const TYPE_LOST = 'lost_in_transit';

    public const TYPE_DAMAGED_IN_TRANSIT = 'damaged_in_transit';

    public const TYPE_OTHER = 'other';

    public const TYPES = [
        self::TYPE_RETURN_NOT_RECEIVED => 'Retur tidak kembali',
        self::TYPE_RETURN_DAMAGED => 'Retur kembali rusak / tidak sesuai',
        self::TYPE_LOST => 'Paket hilang di kurir',
        self::TYPE_DAMAGED_IN_TRANSIT => 'Paket rusak di perjalanan',
        self::TYPE_OTHER => 'Lainnya',
    ];

    public const PARTIES = [
        'marketplace' => 'Marketplace',
        'courier' => 'Kurir / ekspedisi',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Siapkan bukti',
        self::STATUS_SUBMITTED => 'Diajukan',
        self::STATUS_APPROVED => 'Disetujui, dana belum masuk',
        self::STATUS_REJECTED => 'Ditolak',
        self::STATUS_PAID => 'Dana diterima',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    /** Klaim yang masih perlu ditindaklanjuti. */
    public const OPEN_STATUSES = [self::STATUS_DRAFT, self::STATUS_SUBMITTED, self::STATUS_APPROVED];

    /**
     * Perpindahan status yang boleh. Ditolak boleh diajukan ulang (banding);
     * klaim yang sudah selesai boleh dibuka lagi ke "Diajukan" bila salah catat.
     */
    public const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_SUBMITTED, self::STATUS_CANCELLED],
        self::STATUS_SUBMITTED => [self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_PAID, self::STATUS_DRAFT, self::STATUS_CANCELLED],
        self::STATUS_APPROVED => [self::STATUS_PAID, self::STATUS_SUBMITTED, self::STATUS_CANCELLED],
        self::STATUS_REJECTED => [self::STATUS_SUBMITTED],
        self::STATUS_PAID => [self::STATUS_APPROVED],
        self::STATUS_CANCELLED => [self::STATUS_DRAFT],
    ];

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'channel_order_id' => ChannelOrder::class,
        'channel_return_id' => ChannelReturn::class,
        'return_receipt_id' => ReturnReceipt::class,
        'shipment_order_id' => ShipmentOrder::class,
    ];

    protected $fillable = [
        'code', 'type', 'party', 'status', 'channel_account_id', 'channel_order_id', 'channel_return_id',
        'return_receipt_id', 'shipment_order_id', 'external_order_id', 'tracking_number', 'courier',
        'external_claim_ref', 'incident_date', 'deadline_date', 'description', 'claimed_amount',
        'approved_amount', 'received_amount', 'received_date', 'resolution_note', 'submitted_at',
        'resolved_at', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'incident_date' => 'date',
            'deadline_date' => 'date',
            'received_date' => 'date',
            'claimed_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'received_amount' => 'decimal:2',
            'submitted_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function codePrefix(): string
    {
        return 'KLM-'.now()->format('Ym').'-';
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function channelOrder(): BelongsTo
    {
        return $this->belongsTo(ChannelOrder::class);
    }

    public function channelReturn(): BelongsTo
    {
        return $this->belongsTo(ChannelReturn::class);
    }

    public function returnReceipt(): BelongsTo
    {
        return $this->belongsTo(ReturnReceipt::class);
    }

    public function shipmentOrder(): BelongsTo
    {
        return $this->belongsTo(ShipmentOrder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MarketplaceClaimItem::class)->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MarketplaceClaimAttachment::class)->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MarketplaceClaimEvent::class)->orderByDesc('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Batas pengajuan sudah lewat padahal klaim belum diajukan. */
    public function isOverdue(): bool
    {
        return $this->status === self::STATUS_DRAFT && $this->deadline_date !== null && $this->deadline_date->lt(today());
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'type_label' => self::TYPES[$this->type] ?? $this->type,
            'party_label' => self::PARTIES[$this->party] ?? $this->party,
            'status_label' => self::STATUSES[$this->status] ?? $this->status,
            'is_open' => $this->isOpen(),
            'is_overdue' => $this->isOverdue(),
            'next_statuses' => self::TRANSITIONS[$this->status] ?? [],
        ];
    }
}
