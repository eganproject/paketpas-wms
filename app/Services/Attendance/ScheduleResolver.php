<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\ShiftPattern;
use App\Models\WorkSchedule;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Shift seorang karyawan pada satu tanggal.
 *
 * Urutan: jadwal per tanggal (work_schedules) > pola shift > jam kerja
 * karyawan. Semua bahan dimuat sekali per rentang (tiga kueri berapa pun
 * jumlah karyawan dan harinya), lalu dihitung di memori.
 */
class ScheduleResolver
{
    public const SOURCE_SCHEDULE = 'jadwal';

    public const SOURCE_PATTERN = 'pola';

    public const SOURCE_DEFAULT = 'jam_kerja';

    /** @var Collection<int, Collection<string, WorkSchedule>> */
    private Collection $overrides;

    /** @var Collection<int, ShiftPattern> */
    private Collection $patterns;

    /** @var Collection<int, WorkShift> */
    private Collection $shifts;

    /**
     * @param  Collection<int, Employee>  $employees
     */
    public function __construct(Collection $employees, CarbonImmutable $from, CarbonImmutable $to)
    {
        $ids = $employees->pluck('id')->filter()->values();

        $this->overrides = $ids->isEmpty() ? collect() : WorkSchedule::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('date', '>=', $from->format('Y-m-d'))
            ->whereDate('date', '<=', $to->format('Y-m-d'))
            ->get(['id', 'employee_id', 'date', 'work_shift_id', 'note'])
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (WorkSchedule $row) => $row->date->format('Y-m-d')));

        $patternIds = $employees->pluck('shift_pattern_id')->filter()->unique()->values();
        $this->patterns = $patternIds->isEmpty() ? collect() : ShiftPattern::query()->whereIn('id', $patternIds)->get()->keyBy('id');

        $shiftIds = $this->overrides->flatten(1)->pluck('work_shift_id')
            ->merge($this->patterns->flatMap(fn (ShiftPattern $pattern) => $pattern->shiftIds()))
            ->merge($employees->pluck('work_shift_id'))
            ->filter()->unique()->values();

        // Jam kerja karyawan yang sudah dimuat tidak perlu dimuat ulang.
        $loaded = $employees->filter(fn (Employee $employee) => $employee->relationLoaded('workShift') && $employee->workShift)
            ->map(fn (Employee $employee) => $employee->workShift)
            ->keyBy('id');
        $missing = $shiftIds->diff($loaded->keys());
        $this->shifts = $loaded->union($missing->isEmpty() ? collect() : WorkShift::query()->whereIn('id', $missing)->get()->keyBy('id'));
    }

    /**
     * @return array{shift: ?WorkShift, scheduled: bool, source: ?string, note: ?string}
     *   shift: shift yang berlaku (null = libur atau tanpa jadwal),
     *   scheduled: karyawan punya jadwal (pola/jam kerja/jadwal) di tanggal ini.
     */
    public function resolve(Employee $employee, CarbonImmutable $date): array
    {
        $key = $date->format('Y-m-d');
        $override = $this->overrides->get($employee->id)?->get($key);

        if ($override) {
            return [
                'shift' => $override->work_shift_id ? $this->shifts->get($override->work_shift_id) : null,
                'scheduled' => true,
                'source' => self::SOURCE_SCHEDULE,
                'note' => $override->note,
            ];
        }

        $pattern = $employee->shift_pattern_id ? $this->patterns->get($employee->shift_pattern_id) : null;

        if ($pattern) {
            $start = $employee->pattern_start_date ?? $employee->joined_at ?? $date;
            $shiftId = $pattern->shiftIdOn($date, CarbonImmutable::parse($start));

            return [
                'shift' => $shiftId ? $this->shifts->get($shiftId) : null,
                'scheduled' => true,
                'source' => self::SOURCE_PATTERN,
                'note' => null,
            ];
        }

        $shift = $employee->work_shift_id ? $this->shifts->get($employee->work_shift_id) : null;

        return [
            'shift' => $shift && $shift->worksOn($date) ? $shift : null,
            'scheduled' => $shift !== null,
            'source' => $shift ? self::SOURCE_DEFAULT : null,
            'note' => null,
        ];
    }

    /**
     * Shift acuan untuk menentukan jendela tap di hari libur: jam kerja
     * karyawan, atau shift pertama di polanya.
     */
    public function referenceShift(Employee $employee): ?WorkShift
    {
        if ($employee->work_shift_id && $this->shifts->has($employee->work_shift_id)) {
            return $this->shifts->get($employee->work_shift_id);
        }

        $pattern = $employee->shift_pattern_id ? $this->patterns->get($employee->shift_pattern_id) : null;
        $first = $pattern?->shiftIds()[0] ?? null;

        return $first ? $this->shifts->get($first) : null;
    }

    /** Shift satu karyawan pada satu tanggal, tanpa menyiapkan rentang sendiri. */
    public static function forDay(Employee $employee, CarbonImmutable $date): array
    {
        return (new self(collect([$employee]), $date, $date))->resolve($employee, $date);
    }
}
