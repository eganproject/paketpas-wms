<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Izin, sakit, atau cuti yang dicatat admin. Hari-hari ini tidak dihitung
 * "tidak hadir".
 */
class AttendanceLeave extends Model implements \App\Hr\ApprovableRequest
{
    use \App\Tenancy\BelongsToTenant;
    use \App\Hr\HasApprovalFlow;

    public const TYPES = [
        'izin' => 'Izin',
        'sakit' => 'Sakit',
        'cuti' => 'Cuti',
    ];

    public const VARIANTS = [
        'izin' => 'warning',
        'sakit' => 'info',
        'cuti' => 'purple',
    ];

    protected $fillable = [
        'employee_id', 'type', 'leave_type_id', 'start_date', 'end_date', 'is_half_day', 'days_taken',
        'reason', 'attachment_path', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_half_day' => 'boolean',
            'days_taken' => 'float',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public static function approvalType(): string
    {
        return 'leave';
    }

    public function approvalSummary(): string
    {
        $days = $this->days();

        return $this->typeLabel().' '.($this->is_half_day ? '½ hari' : \App\Payroll\PayslipCalculator::number($days).' hari')
            .' ('.$this->periodLabel().')';
    }

    /** Saldo cuti cukup (bila jenisnya memakai saldo). */
    public function guardApprove(): void
    {
        app(\App\Hr\LeaveBalances::class)->guard($this);
    }

    /** Hanya catatan yang disetujui yang memengaruhi absensi dan saldo. */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where($this->getTable().'.status', \App\Hr\ApprovalFlow::APPROVED);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Catatan yang menyentuh rentang tanggal ini.
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return $query->whereDate('start_date', '<=', $to->format('Y-m-d'))
            ->whereDate('end_date', '>=', $from->format('Y-m-d'));
    }

    public function covers(CarbonInterface $date): bool
    {
        $day = $date->format('Y-m-d');

        return $this->start_date->format('Y-m-d') <= $day && $this->end_date->format('Y-m-d') >= $day;
    }

    public function typeLabel(): string
    {
        if ($this->leave_type_id && $this->relationLoaded('leaveType') && $this->leaveType) {
            return $this->leaveType->name;
        }

        return self::TYPES[$this->type] ?? $this->type;
    }

    public function variant(): string
    {
        return self::VARIANTS[$this->type] ?? 'neutral';
    }

    public function days(): float
    {
        if ($this->days_taken !== null) {
            return (float) $this->days_taken;
        }

        $days = $this->start_date->diffInDays($this->end_date) + 1;

        return $this->is_half_day ? 0.5 : $days;
    }

    public function periodLabel(): string
    {
        $start = $this->start_date;
        $end = $this->end_date;

        if ($start->isSameDay($end)) {
            return $start->translatedFormat('j M Y');
        }

        return $start->isSameMonth($end)
            ? $start->format('j').'–'.$end->translatedFormat('j M Y')
            : $start->translatedFormat('j M').' – '.$end->translatedFormat('j M Y');
    }

    /**
     * Nilai turunan untuk tampilan Next.js (lihat ViewDataSerializer).
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();
        $hasDates = ! empty($attributes['start_date']) && ! empty($attributes['end_date']);

        return [
            'type_label' => array_key_exists('type', $attributes) ? $this->typeLabel() : null,
            'variant' => array_key_exists('type', $attributes) ? $this->variant() : null,
            'days' => $hasDates && array_key_exists('is_half_day', $attributes) ? $this->days() : null,
            'period_label' => $hasDates ? $this->periodLabel() : null,
            'has_attachment' => filled($attributes['attachment_path'] ?? null),
            'category_label' => array_key_exists('type', $attributes) ? (self::TYPES[$attributes['type']] ?? $attributes['type']) : null,
        ] + $this->approvalFrontendAttributes();
    }
}
