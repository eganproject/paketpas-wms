<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Langganan satu tenant (satu baris per tenant). Status hanya diubah lewat
 * App\Billing\SubscriptionManager supaya setiap perpindahan tercatat.
 *
 * Tenant tanpa langganan (mis. tenant 1, milik Paketpas sendiri) tidak
 * dibatasi paket dan tidak pernah ditagih.
 */
class Subscription extends Model
{
    use BelongsToTenant;

    public const TRIALING = 'trialing';

    public const ACTIVE = 'active';

    public const PAST_DUE = 'past_due';

    public const SUSPENDED = 'suspended';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::TRIALING, self::ACTIVE, self::PAST_DUE, self::SUSPENDED, self::CANCELLED];

    public const STATUS_LABELS = [
        self::TRIALING => 'Masa uji coba',
        self::ACTIVE => 'Aktif',
        self::PAST_DUE => 'Menunggak',
        self::SUSPENDED => 'Ditangguhkan',
        self::CANCELLED => 'Berhenti',
    ];

    /** Status yang membuat tenant hanya bisa membaca. Data tidak dihapus. */
    public const READ_ONLY_STATUSES = [self::SUSPENDED, self::CANCELLED];

    public const CYCLE_MONTHLY = 'monthly';

    public const CYCLE_YEARLY = 'yearly';

    public const CYCLES = [self::CYCLE_MONTHLY => 'Bulanan', self::CYCLE_YEARLY => 'Tahunan'];

    protected $fillable = ['plan_id', 'billing_cycle'];

    protected $attributes = [
        'billing_cycle' => self::CYCLE_MONTHLY,
        'cancel_at_period_end' => false,
    ];

    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'grace_ends_at' => 'datetime',
            'suspended_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    public function isReadOnly(): bool
    {
        return in_array($this->status, self::READ_ONLY_STATUSES, true);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** Akhir masa yang sudah dibayar (atau akhir trial). */
    public function paidThrough(): ?Carbon
    {
        return $this->status === self::TRIALING ? $this->trial_ends_at : $this->current_period_end;
    }

    /**
     * Nilai turunan untuk tampilan Next.js (lihat ViewDataSerializer).
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();
        $hasStatus = array_key_exists('status', $attributes);

        return [
            'status_label' => $hasStatus ? $this->statusLabel() : null,
            'cycle_label' => self::CYCLES[$attributes['billing_cycle'] ?? ''] ?? null,
            'is_read_only' => $hasStatus ? $this->isReadOnly() : null,
            'paid_through' => $hasStatus ? $this->paidThrough() : null,
        ];
    }
}
