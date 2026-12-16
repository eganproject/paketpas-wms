<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris slip gaji (pendapatan, potongan, beban perusahaan, atau keterangan). */
class PayslipLine extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['payslip_id', 'group', 'code', 'label', 'line_amount', 'quantity', 'is_taxable', 'note', 'sort'];

    protected function casts(): array
    {
        return ['line_amount' => 'float', 'quantity' => 'float', 'is_taxable' => 'boolean'];
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }
}
