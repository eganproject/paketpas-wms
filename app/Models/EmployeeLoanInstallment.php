<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu cicilan kasbon/pinjaman. */
class EmployeeLoanInstallment extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['number', 'period', 'amount', 'payroll_run_id', 'paid_at', 'paid_via', 'note'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'paid_at' => 'datetime', 'number' => 'integer'];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }
}
