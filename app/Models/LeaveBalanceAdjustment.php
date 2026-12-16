<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tambah/kurang saldo cuti satu tahun: saldo awal saat pindah sistem,
 * koreksi manual, atau cuti pengganti dari lembur.
 */
class LeaveBalanceAdjustment extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const KINDS = [
        'manual' => 'Penyesuaian',
        'opening' => 'Saldo awal',
        'overtime' => 'Dari lembur',
    ];

    protected $fillable = ['employee_id', 'leave_type_id', 'year', 'days', 'kind', 'note', 'overtime_request_id', 'created_by'];

    protected function casts(): array
    {
        return ['days' => 'float', 'year' => 'integer'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'kind_label' => array_key_exists('kind', $attributes) ? (self::KINDS[$attributes['kind']] ?? $attributes['kind']) : null,
        ];
    }
}
