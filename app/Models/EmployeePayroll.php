<?php

namespace App\Models;

use App\Payroll\PayrollConfig;
use App\Payroll\TaxDefaults;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Profil gaji satu karyawan: gaji pokok/upah harian, status PTKP, kepesertaan
 * BPJS, dan rekening tujuan transfer.
 */
class EmployeePayroll extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const BASIS_MONTHLY = 'monthly';

    public const BASIS_DAILY = 'daily';

    public const BASES = [
        self::BASIS_MONTHLY => 'Bulanan',
        self::BASIS_DAILY => 'Harian (per hari hadir)',
    ];

    protected $fillable = [
        'employee_id', 'pay_basis', 'base_salary', 'daily_wage', 'ptkp_status', 'tax_number', 'tax_method',
        'is_taxable', 'bpjs_kesehatan', 'bpjs_kes_extra_members', 'bpjs_kes_number', 'bpjs_ketenagakerjaan',
        'bpjs_pension', 'bpjs_tk_number', 'bank_name', 'bank_account_number', 'bank_account_name', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_salary' => 'decimal:2',
            'daily_wage' => 'decimal:2',
            'is_taxable' => 'boolean',
            'bpjs_kesehatan' => 'boolean',
            'bpjs_kes_extra_members' => 'integer',
            'bpjs_ketenagakerjaan' => 'boolean',
            'bpjs_pension' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'pay_basis_label' => array_key_exists('pay_basis', $attributes) ? (self::BASES[$this->pay_basis] ?? $this->pay_basis) : null,
            'tax_method_label' => array_key_exists('tax_method', $attributes) && $this->tax_method
                ? (PayrollConfig::TAX_METHODS[$this->tax_method] ?? $this->tax_method) : null,
            'ter_category' => array_key_exists('ptkp_status', $attributes) ? (TaxDefaults::PTKP_CATEGORY[$this->ptkp_status] ?? null) : null,
        ];
    }
}
