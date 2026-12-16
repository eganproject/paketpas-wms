<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu lapisan tabel TER / Pasal 17 milik klien (lihat App\Payroll\TaxTables). */
class PayrollTaxBracket extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['table_code', 'upper_limit', 'rate'];

    protected function casts(): array
    {
        return ['upper_limit' => 'decimal:2', 'rate' => 'decimal:4'];
    }
}
