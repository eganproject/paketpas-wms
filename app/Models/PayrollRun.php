<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Proses gaji satu periode. Alur: Draft (bisa dihitung ulang dan diubah) →
 * Disetujui (terkunci, terjurnal sebagai utang gaji) → Dibayar.
 */
class PayrollRun extends Model
{
    use \App\Tenancy\BelongsToTenant;

    use GeneratesDocumentCode;

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const PAID = 'paid';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::APPROVED => 'Disetujui',
        self::PAID => 'Dibayar',
    ];

    protected $fillable = [
        'code', 'period', 'period_start', 'period_end', 'thr_date', 'pay_date', 'status', 'notes', 'employees_count',
        'total_earnings', 'total_deductions', 'total_net_pay', 'total_employer_contributions', 'total_pph21',
        'created_by', 'approved_by', 'approved_at', 'paid_by', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'thr_date' => 'date',
            'pay_date' => 'date',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'total_earnings' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'total_net_pay' => 'decimal:2',
            'total_employer_contributions' => 'decimal:2',
            'total_pph21' => 'decimal:2',
        ];
    }

    protected static function codePrefix(): string
    {
        return 'GJ-';
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function periodLabel(): string
    {
        return \Carbon\CarbonImmutable::parse($this->period.'-01')->translatedFormat('F Y');
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'status_label' => array_key_exists('status', $attributes) ? (self::STATUSES[$this->status] ?? $this->status) : null,
            'period_label' => array_key_exists('period', $attributes) ? $this->periodLabel() : null,
        ];
    }
}
