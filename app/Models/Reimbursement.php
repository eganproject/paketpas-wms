<?php

namespace App\Models;

use App\Hr\ApprovableRequest;
use App\Hr\ApprovalFlow;
use App\Hr\HasApprovalFlow;
use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * Klaim reimbursement karyawan. Dibayar lewat gaji (baris pendapatan di slip
 * proses gaji berikutnya) atau langsung (ditandai dibayar oleh admin).
 */
class Reimbursement extends Model implements ApprovableRequest
{
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;
    use HasApprovalFlow;

    public const PAYOUTS = [
        'payroll' => 'Ikut gaji',
        'direct' => 'Dibayar langsung',
    ];

    protected $fillable = [
        'code', 'employee_id', 'reimbursement_type_id', 'expense_date', 'amount', 'approved_amount',
        'description', 'receipt_path', 'payout',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'amount' => 'float',
            'approved_amount' => 'float',
            'paid_at' => 'datetime',
        ];
    }

    protected static function codePrefix(): string
    {
        return 'RB-';
    }

    public static function approvalType(): string
    {
        return 'reimbursement';
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(ReimbursementType::class, 'reimbursement_type_id');
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function payableAmount(): float
    {
        return (float) ($this->approved_amount ?? $this->amount);
    }

    public function approvalSummary(): string
    {
        $type = $this->relationLoaded('type') && $this->type ? $this->type->name : 'Reimbursement';

        return $type.' '.\App\Payroll\PayslipCalculator::rupiah($this->payableAmount()).' ('.$this->expense_date->translatedFormat('j M Y').')';
    }

    /** Batas per klaim dan batas setahun per jenis. */
    public function guardApprove(): void
    {
        $type = $this->type()->first();

        if (! $type) {
            return;
        }

        $amount = $this->payableAmount();

        if ($type->per_claim_limit !== null && $amount > $type->per_claim_limit + 0.001) {
            throw ValidationException::withMessages(['amount' => 'Melebihi batas per klaim '.\App\Payroll\PayslipCalculator::rupiah($type->per_claim_limit).'.']);
        }

        if ($type->annual_limit !== null) {
            $year = $this->expense_date->format('Y');
            $used = (float) static::query()
                ->where('employee_id', $this->employee_id)
                ->where('reimbursement_type_id', $type->id)
                ->where('status', ApprovalFlow::APPROVED)
                ->whereKeyNot($this->id)
                ->whereYear('expense_date', $year)
                ->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(approved_amount, amount)'));

            if ($used + $amount > $type->annual_limit + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => 'Melebihi batas setahun '.\App\Payroll\PayslipCalculator::rupiah($type->annual_limit)
                        .'. Sudah terpakai '.\App\Payroll\PayslipCalculator::rupiah($used).' di '.$year.'.',
                ]);
            }
        }
    }

    /** Disetujui, dibayar lewat gaji, dan belum dibayar. */
    public function scopeAwaitingPayroll(Builder $query): Builder
    {
        return $query->where('status', ApprovalFlow::APPROVED)->where('payout', 'payroll')->whereNull('paid_at');
    }

    public function payStatusLabel(): string
    {
        return match (true) {
            $this->paid_at !== null => 'Sudah dibayar',
            $this->status !== ApprovalFlow::APPROVED => '—',
            $this->payout === 'payroll' && $this->payroll_run_id => 'Masuk proses gaji',
            default => 'Belum dibayar',
        };
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'payout_label' => isset($attributes['payout']) ? (self::PAYOUTS[$attributes['payout']] ?? null) : null,
            'payable_amount' => array_key_exists('amount', $attributes) ? $this->payableAmount() : null,
            'pay_status_label' => array_key_exists('paid_at', $attributes) && array_key_exists('status', $attributes) ? $this->payStatusLabel() : null,
            'has_receipt' => filled($attributes['receipt_path'] ?? null),
        ] + $this->approvalFrontendAttributes();
    }
}
