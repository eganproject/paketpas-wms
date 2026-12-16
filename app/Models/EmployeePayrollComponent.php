<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Nilai komponen gaji untuk satu karyawan (menimpa nilai bawaan komponen). */
class EmployeePayrollComponent extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['employee_id', 'payroll_component_id', 'component_amount'];

    protected function casts(): array
    {
        return ['component_amount' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class, 'payroll_component_id');
    }
}
