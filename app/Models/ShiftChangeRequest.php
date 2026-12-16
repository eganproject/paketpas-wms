<?php

namespace App\Models;

use App\Hr\ApprovableRequest;
use App\Hr\HasApprovalFlow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tukar shift: karyawan minta shift lain (atau libur) pada satu tanggal.
 * Disetujui = jadwal tanggal itu diganti (work_schedules).
 */
class ShiftChangeRequest extends Model implements ApprovableRequest
{
    use \App\Tenancy\BelongsToTenant;
    use HasApprovalFlow;

    protected $fillable = ['employee_id', 'date', 'from_shift_id', 'to_shift_id', 'reason'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public static function approvalType(): string
    {
        return 'shift_change';
    }

    public function fromShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class, 'from_shift_id');
    }

    public function toShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class, 'to_shift_id');
    }

    public function approvalSummary(): string
    {
        $name = fn (?WorkShift $shift) => $shift ? $shift->name.' '.$shift->timeRange() : 'Libur';
        $from = $this->relationLoaded('fromShift') ? $name($this->fromShift) : null;
        $to = $this->relationLoaded('toShift') ? $name($this->toShift) : null;

        return 'Tukar shift '.$this->date->translatedFormat('j M Y').($from && $to ? ": {$from} → {$to}" : '');
    }

    public function onApproved(): void
    {
        WorkSchedule::put($this->employee_id, $this->date->format('Y-m-d'), $this->to_shift_id, 'Tukar shift #'.$this->id);
    }

    public function onRevoked(): void
    {
        WorkSchedule::query()
            ->where('employee_id', $this->employee_id)
            ->whereDate('date', $this->date->format('Y-m-d'))
            ->where('note', 'Tukar shift #'.$this->id)
            ->delete();
    }

    public function frontendAttributes(): array
    {
        return $this->approvalFrontendAttributes();
    }
}
