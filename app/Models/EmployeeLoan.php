<?php

namespace App\Models;

use App\Hr\ApprovableRequest;
use App\Hr\ApprovalFlow;
use App\Hr\HasApprovalFlow;
use App\Models\Concerns\GeneratesDocumentCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Kasbon atau pinjaman karyawan. Saat disetujui, jadwal cicilan dibuat;
 * cicilan yang jatuh tempo dipotong otomatis di proses gaji.
 */
class EmployeeLoan extends Model implements ApprovableRequest
{
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;
    use HasApprovalFlow;

    public const PAID_OFF = 'paid_off';

    public const KINDS = [
        'kasbon' => 'Kasbon',
        'pinjaman' => 'Pinjaman',
    ];

    protected $fillable = [
        'code', 'employee_id', 'kind', 'principal', 'installments', 'installment_amount',
        'start_period', 'reason', 'disbursed_at',
    ];

    protected function casts(): array
    {
        return [
            'principal' => 'float',
            'installments' => 'integer',
            'installment_amount' => 'float',
            'disbursed_at' => 'date',
        ];
    }

    public static function statusLabels(): array
    {
        return [
            ApprovalFlow::PENDING => 'Menunggu',
            ApprovalFlow::APPROVED => 'Berjalan',
            ApprovalFlow::REJECTED => 'Ditolak',
            ApprovalFlow::CANCELLED => 'Dibatalkan',
            self::PAID_OFF => 'Lunas',
        ];
    }

    protected static function codePrefix(): string
    {
        return 'KB-';
    }

    public static function approvalType(): string
    {
        return 'loan';
    }

    public function schedule(): HasMany
    {
        return $this->hasMany(EmployeeLoanInstallment::class)->orderBy('number');
    }

    public function approvalSummary(): string
    {
        return (self::KINDS[$this->kind] ?? 'Kasbon').' '.\App\Payroll\PayslipCalculator::rupiah($this->principal)
            .' · '.$this->installments.'x cicilan mulai '.CarbonImmutable::parse($this->start_period.'-01')->translatedFormat('M Y');
    }

    /**
     * Rincian cicilan: rata, sisa pembulatan masuk cicilan terakhir.
     *
     * @return list<array{number: int, period: string, amount: float}>
     */
    public function plan(): array
    {
        $count = max(1, $this->installments);
        $each = round($this->principal / $count, 0);
        $start = CarbonImmutable::parse($this->start_period.'-01');
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $amount = $i === $count - 1 ? round($this->principal - $each * ($count - 1), 2) : $each;
            $rows[] = ['number' => $i + 1, 'period' => $start->addMonthsNoOverflow($i)->format('Y-m'), 'amount' => $amount];
        }

        return $rows;
    }

    public function onApproved(): void
    {
        $this->schedule()->delete();

        foreach ($this->plan() as $row) {
            $this->schedule()->create($row);
        }

        $this->forceFill(['disbursed_at' => $this->disbursed_at ?? now()->toDateString()])->save();
        app(\App\Hr\HrJournal::class)->loan($this);
    }

    /** Dicabut: cicilan yang belum dibayar dihapus; yang sudah tetap tercatat. */
    public function onRevoked(): void
    {
        $started = $this->schedule()->where(fn ($q) => $q->whereNotNull('paid_at')->orWhereNotNull('payroll_run_id'))->exists();

        if ($started) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'status' => 'Kasbon yang cicilannya sudah dibayar atau masuk proses gaji tidak bisa dibatalkan.',
            ]);
        }

        $this->schedule()->delete();
        app(\App\Hr\HrJournal::class)->loan($this);
    }

    /** Tandai lunas bila semua cicilan sudah dibayar. */
    public function refreshPaidOff(): void
    {
        if (! in_array($this->status, [ApprovalFlow::APPROVED, self::PAID_OFF], true)) {
            return;
        }

        $open = $this->schedule()->whereNull('paid_at')->exists();
        $this->forceFill(['status' => $open ? ApprovalFlow::APPROVED : self::PAID_OFF])->save();
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::PAID_OFF => 'success',
            ApprovalFlow::APPROVED => 'info',
            ApprovalFlow::REJECTED => 'danger',
            ApprovalFlow::CANCELLED => 'neutral',
            default => 'warning',
        };
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'kind_label' => isset($attributes['kind']) ? (self::KINDS[$attributes['kind']] ?? null) : null,
            'paid_amount' => $this->relationLoaded('schedule') ? (float) $this->schedule->whereNotNull('paid_at')->sum('amount') : null,
            'remaining_amount' => $this->relationLoaded('schedule') ? (float) $this->schedule->whereNull('paid_at')->sum('amount') : null,
        ] + $this->approvalFrontendAttributes();
    }
}
