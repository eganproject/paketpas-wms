<?php

namespace App\Payroll;

use App\Models\Employee;
use App\Models\EmployeePayroll;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\User;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\AttendanceDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Membuat dan menghitung ulang proses gaji satu periode dari profil gaji,
 * komponen, dan absensi.
 *
 * Isian manual di slip (jam lembur, baris tambahan, tanda masa pajak
 * terakhir, catatan) tidak hilang ketika slip dihitung ulang.
 */
class PayrollRunner
{
    public function __construct(
        private readonly AttendanceCalculator $attendance,
    ) {
    }

    /**
     * Rentang absensi untuk satu periode gaji. Tanpa tanggal tutup buku:
     * tanggal 1 sampai akhir bulan. Dengan tanggal tutup buku N: tanggal N+1
     * bulan sebelumnya sampai tanggal N bulan ini.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function periodRange(string $period, ?PayrollConfig $config = null): array
    {
        $config ??= PayrollConfig::make();
        $month = CarbonImmutable::parse($period.'-01')->startOfMonth();

        if (! $config->bool('payroll.use_cutoff')) {
            return [$month, $month->endOfMonth()->startOfDay()];
        }

        $day = max(1, min(28, (int) $config->get('payroll.cutoff_day')));
        $end = $month->setDay($day);
        $start = $month->subMonthNoOverflow()->setDay($day)->addDay();

        return [$start, $end];
    }

    public function create(string $period, ?User $user, ?string $notes = null): PayrollRun
    {
        [$start, $end] = $this->periodRange($period);

        return DB::transaction(function () use ($period, $start, $end, $user, $notes) {
            $run = PayrollRun::create([
                'code' => PayrollRun::nextCode(),
                'period' => $period,
                'period_start' => $start->format('Y-m-d'),
                'period_end' => $end->format('Y-m-d'),
                'status' => PayrollRun::DRAFT,
                'notes' => $notes,
                'created_by' => $user?->id,
            ]);

            $this->generate($run);

            return $run->refresh();
        });
    }

    /**
     * Hitung (ulang) seluruh slip proses gaji draft. Karyawan baru ikut
     * ditambahkan; slip karyawan yang sudah tidak ikut digaji dihapus.
     */
    public function generate(PayrollRun $run): void
    {
        $this->assertDraft($run);

        DB::transaction(function () use ($run) {
            $employees = $this->eligibleEmployees($run);
            $existing = $run->payslips()->get()->keyBy('employee_id');

            $run->payslips()->whereNotIn('employee_id', $employees->pluck('id'))->delete();

            $days = $this->attendanceDays($employees, $run);
            $config = PayrollConfig::make();
            $calculator = new PayslipCalculator($config, new TaxTables);
            $components = PayrollComponent::query()->active()->orderBy('sort')->orderBy('name')->get();

            foreach ($employees as $employee) {
                $payslip = $existing->get($employee->id) ?? new Payslip([
                    'payroll_run_id' => $run->id,
                    'employee_id' => $employee->id,
                    'is_final_period' => str_ends_with($run->period, '-12'),
                ]);

                $this->fill($payslip, $employee, $run, $days->get($employee->id, collect()), $components, $calculator);
            }

            $this->refreshTotals($run);
        });
    }

    /** Hitung ulang satu slip setelah isiannya diubah. */
    public function recalculate(Payslip $payslip, PayrollRun $run): void
    {
        $this->assertDraft($run);

        DB::transaction(function () use ($payslip, $run) {
            $employee = Employee::query()->with(['payroll', 'payrollComponents', 'workShift'])->findOrFail($payslip->employee_id);
            $days = $this->attendanceDays(collect([$employee]), $run);
            $components = PayrollComponent::query()->active()->orderBy('sort')->orderBy('name')->get();
            $calculator = new PayslipCalculator(PayrollConfig::make(), new TaxTables);

            $this->fill($payslip, $employee, $run, $days->get($employee->id, collect()), $components, $calculator);
            $this->refreshTotals($run);
        });
    }

    /** @return Collection<int, Employee> */
    public function eligibleEmployees(PayrollRun $run): Collection
    {
        $end = CarbonImmutable::parse($run->period_end)->format('Y-m-d');

        return Employee::query()
            ->with(['payroll', 'payrollComponents', 'workShift'])
            ->where('is_active', true)
            ->whereHas('payroll', fn ($query) => $query->where('is_active', true))
            ->where(fn ($query) => $query->whereNull('joined_at')->orWhere('joined_at', '<=', $end))
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, Collection<string, AttendanceDay>>
     */
    private function attendanceDays(Collection $employees, PayrollRun $run): Collection
    {
        if ($employees->isEmpty()) {
            return collect();
        }

        return $this->attendance->range(
            $employees,
            CarbonImmutable::parse($run->period_start),
            CarbonImmutable::parse($run->period_end),
        );
    }

    /**
     * @param  Collection<string, AttendanceDay>  $days
     * @param  Collection<int, PayrollComponent>  $components
     */
    private function fill(Payslip $payslip, Employee $employee, PayrollRun $run, Collection $days, Collection $components, PayslipCalculator $calculator): void
    {
        /** @var EmployeePayroll $profile */
        $profile = $employee->payroll;
        $summary = $this->attendance->summarize($days);

        // Hari kerja satu periode penuh menurut jadwal (tanpa melihat tanggal
        // masuk), untuk prorata gaji karyawan baru.
        $periodWorkdays = $days->filter(fn (AttendanceDay $day) => $day->shift !== null
            && $day->shift->worksOn($day->date) && $day->holiday === null)->count();
        $employedWorkdays = $days->filter(fn (AttendanceDay $day) => $day->isWorkday)->count();

        $assigned = $employee->payrollComponents->keyBy('payroll_component_id');
        $componentInput = $components
            ->filter(fn (PayrollComponent $component) => $component->applies_to_all || $assigned->has($component->id))
            ->map(fn (PayrollComponent $component) => [
                'code' => $component->code,
                'label' => $component->name,
                'kind' => $component->kind,
                'calculation' => $component->calculation,
                'amount' => (float) ($assigned->get($component->id)?->component_amount ?? $component->default_amount),
                'is_fixed' => $component->is_fixed,
                'is_taxable' => $component->is_taxable,
            ])->values()->all();

        $manual = collect($payslip->manual_lines ?? [])->map(fn (array $line) => [
            'kind' => ($line['kind'] ?? 'earning') === 'deduction' ? 'deduction' : 'earning',
            'label' => (string) ($line['label'] ?? 'Lain-lain'),
            'amount' => (float) ($line['amount'] ?? 0),
            'is_taxable' => (bool) ($line['is_taxable'] ?? true),
        ])->filter(fn (array $line) => $line['amount'] > 0)->values()->all();

        $input = new PayslipInput(
            payBasis: $profile->pay_basis,
            baseSalary: (float) $profile->base_salary,
            dailyWage: (float) $profile->daily_wage,
            ptkpStatus: $profile->ptkp_status,
            taxMethod: $profile->tax_method,
            taxable: $profile->is_taxable,
            bpjsKesehatan: $profile->bpjs_kesehatan,
            kesExtraMembers: (int) $profile->bpjs_kes_extra_members,
            bpjsKetenagakerjaan: $profile->bpjs_ketenagakerjaan,
            bpjsPension: $profile->bpjs_pension,
            components: $componentInput,
            periodWorkdays: $periodWorkdays,
            employedWorkdays: $employedWorkdays,
            presentDays: (int) $summary['present'],
            absentDays: (int) $summary['absent'],
            permissionDays: (int) $summary['izin'],
            lateCount: (int) $summary['late'],
            lateMinutes: (int) $summary['late_minutes'],
            overtimeDays: (int) $payslip->overtime_days,
            overtimeHours: (float) $payslip->overtime_hours,
            overtimeHolidayHours: (float) $payslip->overtime_holiday_hours,
            manualLines: $manual,
            finalPeriod: (bool) $payslip->is_final_period,
            yearToDate: $this->yearToDate($employee->id, $run),
        );

        $result = $calculator->calculate($input);

        $payslip->fill([
            'employee_code' => $employee->code,
            'employee_name' => $employee->name,
            'position' => $employee->position,
            'pay_basis' => $profile->pay_basis,
            'ptkp_status' => $profile->ptkp_status,
            'tax_method' => $result->taxMethod,
            'ter_category' => $result->terCategory,
            'ter_rate' => $result->terRate,
            'period_workdays' => $periodWorkdays,
            'employed_workdays' => $employedWorkdays,
            'present_days' => $summary['present'],
            'absent_days' => $summary['absent'],
            'permission_days' => $summary['izin'],
            'sick_days' => $summary['sakit'],
            'leave_days' => $summary['cuti'],
            'late_count' => $summary['late'],
            'late_minutes' => $summary['late_minutes'],
            'base_salary' => $profile->pay_basis === EmployeePayroll::BASIS_DAILY ? (float) $profile->daily_wage : (float) $profile->base_salary,
            'total_earnings' => $result->totalEarnings,
            'total_deductions' => $result->totalDeductions,
            'net_pay' => $result->netPay,
            'employer_contributions' => $result->employerContributions,
            'employer_bpjs' => $result->employerBpjs,
            'employee_bpjs' => $result->employeeBpjs,
            'gross_pay' => $result->grossPay,
            'pph21_amount' => $result->pph21,
            'pph21_dtp' => $result->pph21Dtp,
            'pension_deduction' => $result->pensionDeduction,
            'bank_name' => $profile->bank_name,
            'bank_account_number' => $profile->bank_account_number,
            'bank_account_name' => $profile->bank_account_name,
            'tax_number' => $profile->tax_number,
        ]);
        $payslip->save();

        $payslip->lines()->delete();
        // Satu INSERT untuk semua baris slip (dulu satu INSERT per baris,
        // ~9 per karyawan), supaya hitung ulang gaji tetap cepat untuk
        // ratusan karyawan.
        $now = now();
        PayslipLine::query()->insert(collect($result->lines)->values()->map(fn (array $line, int $index) => [
            'tenant_id' => $payslip->tenant_id,
            'payslip_id' => $payslip->id,
            'group' => $line['group'],
            'code' => $line['code'],
            'label' => $line['label'],
            'line_amount' => $line['line_amount'],
            'quantity' => $line['quantity'] ?? null,
            'is_taxable' => (bool) ($line['is_taxable'] ?? false),
            'note' => $line['note'] ?? null,
            'sort' => $index,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }

    /**
     * Slip yang sudah disetujui/dibayar di tahun pajak yang sama, sebelum
     * periode ini. Dipakai untuk PPh 21 masa pajak terakhir.
     *
     * @return array{gross: float, pph21: float, pension: float, months: int}
     */
    public function yearToDate(int $employeeId, PayrollRun $run): array
    {
        $year = substr($run->period, 0, 4);

        $row = Payslip::query()
            ->where('employee_id', $employeeId)
            ->whereHas('run', fn ($query) => $query
                ->whereIn('status', [PayrollRun::APPROVED, PayrollRun::PAID])
                ->where('period', 'like', $year.'-%')
                ->where('period', '<', $run->period))
            ->selectRaw('COALESCE(SUM(gross_pay), 0) as gross, COALESCE(SUM(pph21_amount), 0) as pph21, COALESCE(SUM(pension_deduction), 0) as pension, COUNT(*) as months')
            ->first();

        return [
            'gross' => (float) $row->gross,
            'pph21' => (float) $row->pph21,
            'pension' => (float) $row->pension,
            'months' => (int) $row->months,
        ];
    }

    public function refreshTotals(PayrollRun $run): void
    {
        $totals = $run->payslips()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total_earnings), 0) as earnings, COALESCE(SUM(total_deductions), 0) as deductions,
                COALESCE(SUM(net_pay), 0) as net, COALESCE(SUM(employer_contributions), 0) as employer, COALESCE(SUM(pph21_amount), 0) as pph21')
            ->first();

        $run->forceFill([
            'employees_count' => (int) $totals->n,
            'total_earnings' => $totals->earnings,
            'total_deductions' => $totals->deductions,
            'total_net_pay' => $totals->net,
            'total_employer_contributions' => $totals->employer,
            'total_pph21' => $totals->pph21,
        ])->save();
    }

    private function assertDraft(PayrollRun $run): void
    {
        if (! $run->isDraft()) {
            throw new RuntimeException('Proses gaji yang sudah disetujui tidak bisa dihitung ulang. Buka kembali dulu.');
        }
    }
}
