<?php

namespace App\Hr;

use App\Models\AttendanceLeave;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveBalanceAdjustment;
use App\Models\LeaveType;
use App\Services\Attendance\ScheduleResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saldo cuti per karyawan per jenis per tahun:
 *
 *   sisa = hak + bawaan tahun lalu + penyesuaian - cuti bersama - terpakai
 *
 *  - hak: kuota jenis cuti. Cuti tahunan baru berlaku setelah N bulan bekerja
 *    (setelan leave.eligible_months); di tahun hak itu mulai, prorata sisa
 *    bulan. Akrual bulanan: kuota/12 per bulan berjalan.
 *  - bawaan: sisa tahun lalu (tanpa bawaannya sendiri), paling banyak
 *    leave.carry_over_max, hangus setelah leave.carry_over_expiry_month
 *    kecuali sudah terpakai sebelum itu.
 *  - terpakai: hari kerja cuti yang disetujui (days_taken).
 *
 * Semua dihitung per daftar karyawan dengan beberapa kueri berkelompok.
 */
class LeaveBalances
{
    /**
     * Hari kerja yang terpakai bila cuti diambil pada rentang ini: hari
     * yang ada shift-nya dan bukan libur.
     */
    public function workdays(Employee $employee, CarbonImmutable $from, CarbonImmutable $to, bool $halfDay = false): float
    {
        if ($halfDay) {
            return 0.5;
        }

        $resolver = new ScheduleResolver(collect([$employee]), $from, $to);
        $holidays = Holiday::query()
            ->whereDate('date', '>=', $from->format('Y-m-d'))
            ->whereDate('date', '<=', $to->format('Y-m-d'))
            ->pluck('date')
            ->map(fn ($date) => $date->format('Y-m-d'))
            ->flip();

        $count = 0;
        foreach (CarbonPeriod::create($from, $to) as $date) {
            $day = CarbonImmutable::parse($date);
            if (! $holidays->has($day->format('Y-m-d')) && $resolver->resolve($employee, $day)['shift'] !== null) {
                $count++;
            }
        }

        return (float) $count;
    }

    /**
     * Saldo semua karyawan untuk satu jenis cuti dan satu tahun.
     *
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, array{entitled: float, carried: float, adjusted: float, collective: float, used: float, pending: float, remaining: float}>
     */
    public function forType(Collection $employees, LeaveType $type, int $year, ?CarbonImmutable $asOf = null): Collection
    {
        $asOf ??= CarbonImmutable::today();
        $ids = $employees->pluck('id');

        if ($ids->isEmpty()) {
            return collect();
        }

        $adjusted = $this->adjustments($ids, $type, [$year, $year - 1]);
        $used = $this->usage($ids, $type, [$year, $year - 1], ApprovalFlow::APPROVED);
        $pending = $this->usage($ids, $type, [$year], ApprovalFlow::PENDING);
        $isAnnual = $type->system_key === LeaveType::SYSTEM_ANNUAL;
        $collective = $isAnnual && module_setting('leave.collective_deducts') ? $this->collectiveDays($employees, $year, $asOf) : collect();
        $carryMax = $isAnnual ? (float) module_setting('leave.carry_over_max') : 0.0;
        $expiryMonth = (int) module_setting('leave.carry_over_expiry_month');
        $expiry = $expiryMonth > 0 ? CarbonImmutable::create($year, $expiryMonth, 1)->endOfMonth()->startOfDay() : null;
        $usedBeforeExpiry = $carryMax > 0 && $expiry && $asOf->greaterThan($expiry)
            ? $this->usage($ids, $type, [$year], ApprovalFlow::APPROVED, $expiry)
            : collect();

        return $employees->mapWithKeys(function (Employee $employee) use ($type, $year, $asOf, $adjusted, $used, $pending, $collective, $carryMax, $expiry, $usedBeforeExpiry) {
            $id = $employee->id;
            $entitled = $this->entitlement($employee, $type, $year, $asOf);
            $carried = 0.0;

            if ($carryMax > 0) {
                $previous = $this->entitlement($employee, $type, $year - 1, CarbonImmutable::create($year - 1, 12, 31))
                    + (float) ($adjusted[$id][$year - 1] ?? 0)
                    - (float) ($used[$id][$year - 1] ?? 0);
                $carried = max(0, min($carryMax, $previous));

                // Sisa bawaan yang belum terpakai sampai batasnya hangus.
                if ($expiry && $asOf->greaterThan($expiry)) {
                    $carried = min($carried, (float) ($usedBeforeExpiry[$id][$year] ?? 0));
                }
            }

            $row = [
                'entitled' => $entitled,
                'carried' => $carried,
                'adjusted' => (float) ($adjusted[$id][$year] ?? 0),
                'collective' => (float) ($collective[$id] ?? 0),
                'used' => (float) ($used[$id][$year] ?? 0),
                'pending' => (float) ($pending[$id][$year] ?? 0),
            ];
            $row['remaining'] = $row['entitled'] + $row['carried'] + $row['adjusted'] - $row['collective'] - $row['used'];

            return [$id => $row];
        });
    }

    /** Saldo satu karyawan untuk satu jenis. */
    public function one(Employee $employee, LeaveType $type, int $year, ?CarbonImmutable $asOf = null): array
    {
        return $this->forType(collect([$employee]), $type, $year, $asOf)->get($employee->id);
    }

    public function entitlement(Employee $employee, LeaveType $type, int $year, CarbonImmutable $asOf): float
    {
        $quota = (float) $type->annual_quota;

        if ($quota <= 0) {
            return 0.0;
        }

        if ($type->system_key !== LeaveType::SYSTEM_ANNUAL) {
            return $quota;
        }

        $yearStart = CarbonImmutable::create($year, 1, 1);
        $yearEnd = $yearStart->endOfYear()->startOfDay();
        $joined = $employee->joined_at ? CarbonImmutable::parse($employee->joined_at) : null;
        $eligible = $joined?->addMonthsNoOverflow((int) module_setting('leave.eligible_months'));

        if ($eligible && $eligible->greaterThan($yearEnd)) {
            return 0.0;
        }

        // Bulan pertama hak berlaku di tahun ini (1 = Januari).
        $firstMonth = $eligible && $eligible->greaterThan($yearStart) ? (int) $eligible->format('n') : 1;

        if (module_setting('leave.accrual') === 'monthly') {
            $current = $asOf->year > $year ? 12 : ($asOf->year < $year ? 0 : (int) $asOf->format('n'));
            $months = max(0, $current - $firstMonth + 1);
        } else {
            $months = 12 - $firstMonth + 1;
        }

        return floor($quota * $months / 12 * 2) / 2;
    }

    /**
     * Periksa saldo sebelum cuti disetujui.
     */
    public function guard(AttendanceLeave $leave): void
    {
        if (! $leave->leave_type_id || ! module_setting('leave.balance_enabled') || module_setting('leave.allow_negative')) {
            return;
        }

        $type = LeaveType::query()->find($leave->leave_type_id);

        if (! $type || ! $type->uses_balance) {
            return;
        }

        $employee = Employee::query()->findOrFail($leave->employee_id);
        $year = (int) $leave->start_date->format('Y');
        $balance = $this->one($employee, $type, $year, CarbonImmutable::create($year, 12, 31));
        // Cuti ini sendiri belum terhitung terpakai (masih menunggu).
        $available = $balance['remaining'] + ($leave->isApproved() ? $leave->days() : 0);

        if ($leave->days() > $available + 0.001) {
            throw ValidationException::withMessages([
                'leave_type_id' => "Saldo {$type->name} {$employee->name} tidak cukup: sisa "
                    .\App\Payroll\PayslipCalculator::number(max(0, $available)).' hari, diajukan '
                    .\App\Payroll\PayslipCalculator::number($leave->days()).' hari.',
            ]);
        }
    }

    /** @return array<int, array<int, float>> per karyawan, per tahun */
    private function adjustments(Collection $ids, LeaveType $type, array $years): array
    {
        return LeaveBalanceAdjustment::query()
            ->whereIn('employee_id', $ids)
            ->where('leave_type_id', $type->id)
            ->whereIn('year', $years)
            ->groupBy('employee_id', 'year')
            ->selectRaw('employee_id, year, SUM(days) as total')
            ->get()
            ->reduce(function (array $carry, $row) {
                $carry[(int) $row->employee_id][(int) $row->year] = (float) $row->total;

                return $carry;
            }, []);
    }

    /** @return array<int, array<int, float>> per karyawan, per tahun */
    private function usage(Collection $ids, LeaveType $type, array $years, string $status, ?CarbonImmutable $until = null): array
    {
        $min = min($years);
        $max = max($years);
        $yearExpr = DB::connection()->getDriverName() === 'pgsql'
            ? 'CAST(EXTRACT(YEAR FROM start_date) AS INTEGER)'
            : "CAST(strftime('%Y', start_date) AS INTEGER)";

        return AttendanceLeave::query()
            ->whereIn('employee_id', $ids)
            ->where('leave_type_id', $type->id)
            ->where('status', $status)
            ->whereDate('start_date', '>=', $min.'-01-01')
            ->whereDate('start_date', '<=', $until ? $until->format('Y-m-d') : $max.'-12-31')
            ->groupByRaw('employee_id, '.$yearExpr)
            ->selectRaw('employee_id, '.$yearExpr.' as y, SUM(days_taken) as total')
            ->get()
            ->reduce(function (array $carry, $row) {
                $carry[(int) $row->employee_id][(int) $row->y] = (float) $row->total;

                return $carry;
            }, []);
    }

    /**
     * Cuti bersama di tahun ini sampai $asOf yang jatuh di hari kerja
     * karyawan (menurut jadwal) dan setelah ia berhak cuti.
     *
     * @return Collection<int, float>
     */
    private function collectiveDays(Collection $employees, int $year, CarbonImmutable $asOf): Collection
    {
        $end = CarbonImmutable::create($year, 12, 31);
        $end = $asOf->lessThan($end) ? $asOf : $end;
        $dates = Holiday::query()
            ->where('is_collective_leave', true)
            ->whereDate('date', '>=', $year.'-01-01')
            ->whereDate('date', '<=', $end->format('Y-m-d'))
            ->pluck('date')
            ->map(fn ($date) => CarbonImmutable::parse($date->format('Y-m-d')));

        if ($dates->isEmpty()) {
            return collect();
        }

        $resolver = new ScheduleResolver($employees, $dates->min(), $dates->max());
        $months = (int) module_setting('leave.eligible_months');

        return $employees->mapWithKeys(function (Employee $employee) use ($dates, $resolver, $months) {
            $eligible = $employee->joined_at ? CarbonImmutable::parse($employee->joined_at)->addMonthsNoOverflow($months) : null;

            return [$employee->id => (float) $dates->filter(fn (CarbonImmutable $date) => (! $eligible || $date->greaterThanOrEqualTo($eligible))
                && $resolver->resolve($employee, $date)['shift'] !== null)->count()];
        });
    }
}
