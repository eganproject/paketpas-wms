<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Invoice langganan. Nominal dalam rupiah utuh. Dibuat lewat InvoiceIssuer. */
class Invoice extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const OPEN = 'open';

    public const PAID = 'paid';

    public const VOID = 'void';

    public const KIND_SUBSCRIPTION = 'subscription';

    /** Sekali bayar (implementasi, kustomisasi): tidak mengubah status langganan. */
    public const KIND_ONE_TIME = 'one_time';

    public const KIND_LABELS = [
        self::KIND_SUBSCRIPTION => 'Langganan',
        self::KIND_ONE_TIME => 'Sekali bayar',
    ];

    public const STATUS_LABELS = [
        self::OPEN => 'Belum dibayar',
        self::PAID => 'Lunas',
        self::VOID => 'Dibatalkan',
    ];

    protected static array $tenantReferences = [
        'subscription_id' => Subscription::class,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
            'subtotal' => 'integer',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'integer',
            'total' => 'integer',
            'seller' => 'array',
            'buyer' => 'array',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isOneTime(): bool
    {
        return $this->kind === self::KIND_ONE_TIME;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public static function rupiah(int|float|null $amount): string
    {
        return 'Rp '.number_format((float) $amount, 0, ',', '.');
    }

    public function fileName(): string
    {
        return str_replace(['/', '\\'], '-', $this->number).'.pdf';
    }

    /**
     * Nilai turunan untuk tampilan Next.js (lihat ViewDataSerializer).
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $hasStatus = array_key_exists('status', $this->getAttributes());

        return [
            'status_label' => $hasStatus ? $this->statusLabel() : null,
            'is_open' => $hasStatus ? $this->isOpen() : null,
            'kind_label' => array_key_exists('kind', $this->getAttributes())
                ? (self::KIND_LABELS[$this->kind] ?? $this->kind)
                : null,
        ];
    }
}
