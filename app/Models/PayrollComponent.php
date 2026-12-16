<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tunjangan atau potongan berulang, mis. Tunjangan Jabatan (tetap), Uang Makan
 * (per hari hadir), Potongan Koperasi.
 */
class PayrollComponent extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const EARNING = 'earning';

    public const DEDUCTION = 'deduction';

    public const KINDS = [
        self::EARNING => 'Tunjangan / pendapatan',
        self::DEDUCTION => 'Potongan',
    ];

    public const CALCULATIONS = [
        'fixed' => 'Nominal tetap per bulan',
        'per_present_day' => 'Per hari hadir',
        'percent_of_base' => 'Persen dari gaji pokok',
    ];

    protected $fillable = [
        'code', 'name', 'kind', 'calculation', 'default_amount', 'is_fixed', 'is_taxable',
        'applies_to_all', 'is_active', 'sort',
    ];

    protected function casts(): array
    {
        return [
            'default_amount' => 'decimal:2',
            'is_fixed' => 'boolean',
            'is_taxable' => 'boolean',
            'applies_to_all' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeePayrollComponent::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'kind_label' => array_key_exists('kind', $attributes) ? (self::KINDS[$this->kind] ?? $this->kind) : null,
            'calculation_label' => array_key_exists('calculation', $attributes) ? (self::CALCULATIONS[$this->calculation] ?? $this->calculation) : null,
        ];
    }
}
