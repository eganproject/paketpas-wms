<?php

namespace App\Models;

use App\Hr\ApprovableRequest;
use App\Hr\HasApprovalFlow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * Koreksi absen: karyawan lupa tap atau mesin bermasalah. Saat disetujui,
 * jam masuk/pulang yang diajukan dibuat sebagai tap (source = correction),
 * jadi status harian ikut terhitung ulang tanpa mengubah tap asli.
 */
class AttendanceCorrection extends Model implements ApprovableRequest
{
    use \App\Tenancy\BelongsToTenant;
    use HasApprovalFlow;

    protected $fillable = ['employee_id', 'date', 'check_in', 'check_out', 'reason', 'attachment_path'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public static function approvalType(): string
    {
        return 'correction';
    }

    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class);
    }

    public function approvalSummary(): string
    {
        $parts = array_filter([
            $this->check_in ? 'masuk '.substr($this->check_in, 0, 5) : null,
            $this->check_out ? 'pulang '.substr($this->check_out, 0, 5) : null,
        ]);

        return 'Koreksi '.$this->date->translatedFormat('j M Y').': '.implode(', ', $parts);
    }

    public function guardApprove(): void
    {
        if (! $this->check_in && ! $this->check_out) {
            throw ValidationException::withMessages(['check_in' => 'Isi jam masuk atau jam pulang.']);
        }
    }

    /**
     * Tap koreksi. Jam pulang yang lebih kecil dari jam masuk (atau dari jam
     * masuk shift malam) jatuh di hari berikutnya.
     */
    public function onApproved(): void
    {
        $this->punches()->delete();
        $date = CarbonImmutable::parse($this->date->format('Y-m-d'), config('app.timezone'));
        $in = $this->check_in ? $date->setTimeFromTimeString($this->check_in) : null;
        $out = $this->check_out ? $date->setTimeFromTimeString($this->check_out) : null;

        if ($out && $in && $out->lessThanOrEqualTo($in)) {
            $out = $out->addDay();
        } elseif ($out && ! $in) {
            $shift = \App\Services\Attendance\ScheduleResolver::forDay($this->employee()->firstOrFail(), $date)['shift'];
            if ($shift && $shift->end_time <= $shift->start_time && $this->check_out <= $shift->start_time) {
                $out = $out->addDay();
            }
        }

        foreach (array_filter([AttendancePunch::TYPE_IN => $in, AttendancePunch::TYPE_OUT => $out]) as $type => $time) {
            AttendancePunch::create([
                'employee_id' => $this->employee_id,
                'source' => AttendancePunch::SOURCE_CORRECTION,
                'type' => $type,
                'punched_at' => $time,
                'attendance_correction_id' => $this->id,
            ]);
        }
    }

    public function onRevoked(): void
    {
        $this->punches()->delete();
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'check_in_label' => isset($attributes['check_in']) ? substr($attributes['check_in'], 0, 5) : null,
            'check_out_label' => isset($attributes['check_out']) ? substr($attributes['check_out'], 0, 5) : null,
            'has_attachment' => filled($attributes['attachment_path'] ?? null),
        ] + $this->approvalFrontendAttributes();
    }
}
