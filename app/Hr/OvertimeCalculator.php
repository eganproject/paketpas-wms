<?php

namespace App\Hr;

use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Services\Attendance\AttendanceDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Jam lembur yang dibayar per hari, untuk proses gaji dan laporan lembur.
 *
 * Per tanggal kerja:
 *  1. Sumber menit: pengajuan lembur yang disetujui (kompensasi dibayar).
 *     Bila overtime.require_request mati, hari tanpa pengajuan memakai tap:
 *     menit setelah jam pulang, atau seluruh jam hadir di hari libur.
 *  2. overtime.cap_to_actual: menit pengajuan dibatasi irisan jendela
 *     lembur dengan jam hadir (tap masuk sampai tap pulang).
 *  3. Di bawah overtime.min_minutes = 0; lalu dibulatkan ke bawah
 *     (overtime.rounding).
 *  4. Pengali PP 35/2021 Pasal 31:
 *     hari kerja: jam ke-1 1,5x, berikutnya 2x;
 *     hari libur/istirahat: 5 hari kerja seminggu jam 1-8 2x, ke-9 3x,
 *     ke-10 dst 4x; 6 hari kerja seminggu jam 1-7 2x, ke-8 3x, ke-9 dst 4x.
 *     Tarif diambil dari setelan payroll.overtime_* supaya bisa disesuaikan.
 */
class OvertimeCalculator
{
    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, Collection<string, AttendanceDay>>  $days  hasil AttendanceCalculator::range
     * @return Collection<int, array{workday_hours: float, offday_hours: float, weighted_hours: float, days: int, lines: list<array<string, mixed>>}>
     */
    public function forPeriod(Collection $employees, Collection $days, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $requests = OvertimeRequest::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->where('status', ApprovalFlow::APPROVED)
            ->where('compensation', 'paid')
            ->whereDate('date', '>=', $from->format('Y-m-d'))
            ->whereDate('date', '<=', $to->format('Y-m-d'))
            ->get()
            ->groupBy(fn (OvertimeRequest $request) => $request->employee_id.'|'.$request->date->format('Y-m-d'));

        $requireRequest = (bool) module_setting('overtime.require_request');

        return $employees->mapWithKeys(function (Employee $employee) use ($days, $requests, $requireRequest) {
            $total = ['workday_hours' => 0.0, 'offday_hours' => 0.0, 'weighted_hours' => 0.0, 'days' => 0, 'lines' => []];

            foreach ($days->get($employee->id, collect()) as $date => $day) {
                /** @var AttendanceDay $day */
                $dayRequests = $requests->get($employee->id.'|'.$date, collect());
                $minutes = $dayRequests->isNotEmpty()
                    ? $dayRequests->sum(fn (OvertimeRequest $request) => $this->requestMinutes($request, $day))
                    : ($requireRequest ? 0 : $this->automaticMinutes($day));

                $minutes = $this->round((int) $minutes);

                if ($minutes <= 0) {
                    continue;
                }

                $hours = $minutes / 60;
                $offDay = ! $day->isWorkday;
                $weighted = $this->weighted($hours, $offDay, $this->sixDayWeek($day));

                $total[$offDay ? 'offday_hours' : 'workday_hours'] += $hours;
                $total['weighted_hours'] += $weighted;
                $total['days']++;
                $total['lines'][] = [
                    'date' => $date,
                    'hours' => round($hours, 2),
                    'weighted' => round($weighted, 2),
                    'off_day' => $offDay,
                    'source' => $dayRequests->isNotEmpty() ? 'pengajuan' : 'absensi',
                ];
            }

            return [$employee->id => $total];
        });
    }

    /** Menit pengajuan, dibatasi jam hadir bila diatur. */
    public function requestMinutes(OvertimeRequest $request, ?AttendanceDay $day): int
    {
        $minutes = $request->minutes();

        if (! module_setting('overtime.cap_to_actual')) {
            return $minutes;
        }

        $in = $day?->checkIn?->punched_at;
        $out = $day?->checkOut?->punched_at;

        if (! $in || ! $out) {
            return 0;
        }

        [$start, $end] = $request->window();
        $from = max($start->getTimestamp(), $in->getTimestamp());
        $to = min($end->getTimestamp(), $out->getTimestamp());

        return (int) min($minutes, max(0, intdiv($to - $from, 60)));
    }

    /** Tanpa pengajuan: menit lewat jam pulang, atau seluruh jam hadir di hari libur. */
    public function automaticMinutes(AttendanceDay $day): int
    {
        $in = $day->checkIn?->punched_at;
        $out = $day->checkOut?->punched_at;

        if (! $out) {
            return 0;
        }

        if (! $day->isWorkday) {
            return $in ? (int) max(0, intdiv($out->getTimestamp() - $in->getTimestamp(), 60)) : 0;
        }

        if (! $day->shift) {
            return 0;
        }

        [, $end] = $day->shift->boundsOn($day->date);

        return (int) max(0, intdiv($out->getTimestamp() - $end->getTimestamp(), 60));
    }

    public function round(int $minutes): int
    {
        if ($minutes < (int) module_setting('overtime.min_minutes')) {
            return 0;
        }

        $unit = (int) module_setting('overtime.rounding');

        return $unit > 0 ? intdiv($minutes, $unit) * $unit : $minutes;
    }

    /** Jam × pengali. */
    public function weighted(float $hours, bool $offDay, bool $sixDayWeek): float
    {
        $config = \App\Payroll\PayrollConfig::make();

        if (! $offDay) {
            $first = min(1, $hours);

            return $first * $config->float('payroll.overtime_first_hour_rate')
                + max(0, $hours - 1) * $config->float('payroll.overtime_next_hour_rate');
        }

        $base = $config->float('payroll.overtime_holiday_rate');
        $block = $sixDayWeek ? 7 : 8;
        $first = min($block, $hours);
        $second = min(1, max(0, $hours - $block));
        $rest = max(0, $hours - $block - 1);

        return $first * $base + $second * ($base + 1) + $rest * ($base + 2);
    }

    private function sixDayWeek(AttendanceDay $day): bool
    {
        return count($day->shift?->work_days ?? []) >= 6;
    }

    public static function durationLabel(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return trim(($hours ? $hours.' jam ' : '').($rest ? $rest.' mnt' : '')) ?: '0 mnt';
    }
}
