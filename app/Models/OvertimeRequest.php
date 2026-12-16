<?php

namespace App\Models;

use App\Hr\ApprovableRequest;
use App\Hr\HasApprovalFlow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Pengajuan lembur satu tanggal kerja. Yang dibayar dihitung saat proses
 * gaji (App\Hr\OvertimeCalculator): menit disetujui, dibatasi tap absen
 * bila diatur, dibulatkan, lalu dikali pengali PP 35/2021.
 */
class OvertimeRequest extends Model implements ApprovableRequest
{
    use \App\Tenancy\BelongsToTenant;
    use HasApprovalFlow;

    public const COMPENSATIONS = [
        'paid' => 'Dibayar',
        'leave' => 'Cuti pengganti',
    ];

    protected $fillable = [
        'employee_id', 'date', 'start_time', 'end_time', 'planned_minutes', 'approved_minutes', 'compensation', 'reason',
    ];

    protected function casts(): array
    {
        return ['date' => 'date', 'planned_minutes' => 'integer', 'approved_minutes' => 'integer'];
    }

    public static function approvalType(): string
    {
        return 'overtime';
    }

    /** Menit yang disetujui (atau yang diajukan bila belum diubah). */
    public function minutes(): int
    {
        return (int) ($this->approved_minutes ?? $this->planned_minutes);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function window(): array
    {
        $day = CarbonImmutable::parse($this->date->format('Y-m-d'), config('app.timezone'));
        $start = $day->setTimeFromTimeString($this->start_time);
        $end = $day->setTimeFromTimeString($this->end_time);

        // Lembur shift malam (mis. 05:00–07:00 setelah shift 22:00–05:00)
        // jatuh di hari berikutnya; jam selesai lebih kecil = lewat tengah malam.
        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }

    public static function minutesBetween(string $start, string $end): int
    {
        $from = CarbonImmutable::parse('2000-01-01 '.$start);
        $to = CarbonImmutable::parse('2000-01-01 '.$end);

        if ($to->lessThanOrEqualTo($from)) {
            $to = $to->addDay();
        }

        return (int) $from->diffInMinutes($to);
    }

    public function approvalSummary(): string
    {
        return 'Lembur '.$this->date->translatedFormat('j M Y').' '.substr($this->start_time, 0, 5).'–'.substr($this->end_time, 0, 5)
            .' ('.\App\Hr\OvertimeCalculator::durationLabel($this->minutes()).', '.mb_strtolower(self::COMPENSATIONS[$this->compensation] ?? $this->compensation).')';
    }

    /** Lembur yang diganti cuti menambah saldo Cuti Pengganti. */
    public function onApproved(): void
    {
        if ($this->compensation !== 'leave') {
            return;
        }

        $type = LeaveType::query()->where('system_key', LeaveType::SYSTEM_COMPENSATION)->first();
        $hoursPerDay = max(1, (float) module_setting('overtime.leave_hours_per_day'));
        $days = floor($this->minutes() / 60 / $hoursPerDay * 2) / 2;

        if (! $type || $days <= 0) {
            return;
        }

        LeaveBalanceAdjustment::create([
            'employee_id' => $this->employee_id,
            'leave_type_id' => $type->id,
            'year' => (int) $this->date->format('Y'),
            'days' => $days,
            'kind' => 'overtime',
            'note' => 'Lembur '.$this->date->translatedFormat('j M Y'),
            'overtime_request_id' => $this->id,
        ]);
    }

    public function onRevoked(): void
    {
        LeaveBalanceAdjustment::query()->where('overtime_request_id', $this->id)->delete();
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'time_range' => isset($attributes['start_time'], $attributes['end_time'])
                ? substr($attributes['start_time'], 0, 5).'–'.substr($attributes['end_time'], 0, 5) : null,
            'duration_label' => array_key_exists('planned_minutes', $attributes) ? \App\Hr\OvertimeCalculator::durationLabel($this->minutes()) : null,
            'compensation_label' => isset($attributes['compensation']) ? (self::COMPENSATIONS[$attributes['compensation']] ?? null) : null,
        ] + $this->approvalFrontendAttributes();
    }
}
