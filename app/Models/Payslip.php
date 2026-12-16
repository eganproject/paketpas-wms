<?php

namespace App\Models;

use App\Payroll\PayrollConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Slip gaji satu karyawan dalam satu proses gaji. */
class Payslip extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = [
        'payroll_run_id', 'employee_id', 'employee_code', 'employee_name', 'position', 'pay_basis', 'ptkp_status',
        'tax_method', 'ter_category', 'ter_rate', 'period_workdays', 'employed_workdays', 'present_days',
        'absent_days', 'permission_days', 'sick_days', 'leave_days', 'late_count', 'late_minutes',
        'overtime_days', 'overtime_hours', 'overtime_holiday_hours', 'manual_lines', 'is_final_period', 'note',
        'base_salary', 'total_earnings', 'total_deductions', 'net_pay', 'employer_contributions', 'employer_bpjs',
        'employee_bpjs', 'gross_pay', 'pph21_amount', 'pph21_dtp', 'pension_deduction',
        'bank_name', 'bank_account_number', 'bank_account_name', 'tax_number',
        'thr_amount', 'service_months', 'overtime_pay_hours',
    ];

    protected function casts(): array
    {
        return [
            'manual_lines' => 'array',
            'is_final_period' => 'boolean',
            'ter_rate' => 'float',
            'overtime_hours' => 'float',
            'overtime_holiday_hours' => 'float',
            'base_salary' => 'float',
            'total_earnings' => 'float',
            'total_deductions' => 'float',
            'net_pay' => 'float',
            'employer_contributions' => 'float',
            'employer_bpjs' => 'float',
            'employee_bpjs' => 'float',
            'gross_pay' => 'float',
            'pph21_amount' => 'float',
            'pph21_dtp' => 'float',
            'pension_deduction' => 'float',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayslipLine::class)->orderBy('sort');
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'tax_method_label' => array_key_exists('tax_method', $attributes)
                ? (PayrollConfig::TAX_METHODS[$this->tax_method] ?? $this->tax_method) : null,
        ];
    }
}
