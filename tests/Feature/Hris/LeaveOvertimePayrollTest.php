<?php

namespace Tests\Feature\Hris;

use App\Hr\ApprovalFlow;
use App\Hr\LeaveBalances;
use App\Hr\OvertimeCalculator;
use App\Models\AttendanceLeave;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\Holiday;
use App\Models\LeaveBalanceAdjustment;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Reimbursement;
use App\Models\ReimbursementType;
use Carbon\CarbonImmutable;

/**
 * Saldo cuti, lembur dengan pengali PP 35/2021, dan masuknya lembur,
 * reimbursement, kasbon, dan THR ke proses gaji.
 */
class LeaveOvertimePayrollTest extends HrisTestCase
{
    private function profile(Employee $employee, float $salary = 5_190_000): void
    {
        $this->actingAs($this->admin)->put(route('admin.payroll-employees.update', $employee), [
            'pay_basis' => 'monthly', 'base_salary' => $salary, 'ptkp_status' => 'TK/0',
            'is_taxable' => false, 'bpjs_kesehatan' => false, 'bpjs_ketenagakerjaan' => false, 'bpjs_pension' => false,
            'is_active' => true,
        ])->assertSessionHasNoErrors();
    }

    /** Hadir 08:00–17:00 setiap hari kerja Oktober 2026. */
    private function attendOctober(Employee $employee): void
    {
        $date = CarbonImmutable::parse('2026-10-01');
        while ($date->month === 10) {
            if (! $date->isSunday()) {
                $this->punch($employee, $date->format('Y-m-d').' 07:55', $date->format('Y-m-d').' 17:00');
            }
            $date = $date->addDay();
        }
    }

    public function test_annual_leave_entitlement_usage_collective_leave_and_carry_over(): void
    {
        LeaveType::ensureDefaults();
        $type = LeaveType::annual();
        $balances = app(LeaveBalances::class);
        $senior = $this->employee(['name' => 'Senior', 'joined_at' => '2024-02-10']);
        $junior = $this->employee(['name' => 'Junior', 'joined_at' => '2025-07-15']);
        $fresh = $this->employee(['name' => 'Baru', 'joined_at' => '2026-06-01']);

        $asOf = CarbonImmutable::parse('2026-11-03');
        // Senior: penuh 12. Junior: berhak mulai Juli 2026 -> 6/12 x 12 = 6. Baru: belum berhak.
        $this->assertSame(12.0, $balances->one($senior, $type, 2026, $asOf)['entitled']);
        $this->assertSame(6.0, $balances->one($junior, $type, 2026, $asOf)['entitled']);
        $this->assertSame(0.0, $balances->one($fresh, $type, 2026, $asOf)['entitled']);

        // Cuti bersama memotong saldo (setelan bawaan menyala).
        Holiday::create(['date' => '2026-10-20', 'name' => 'Cuti bersama', 'is_collective_leave' => true]);
        AttendanceLeave::create(['employee_id' => $senior->id, 'type' => 'cuti', 'leave_type_id' => $type->id,
            'start_date' => '2026-09-01', 'end_date' => '2026-09-03', 'days_taken' => 3]);
        LeaveBalanceAdjustment::create(['employee_id' => $senior->id, 'leave_type_id' => $type->id, 'year' => 2026, 'days' => 1.5, 'note' => 'Saldo awal']);

        $row = $balances->one($senior, $type, 2026, $asOf);
        $this->assertSame(3.0, $row['used']);
        $this->assertSame(1.0, $row['collective']);
        $this->assertSame(12 + 1.5 - 1 - 3.0, $row['remaining']);

        // Sisa dibawa ke 2027 paling banyak 5 hari, hangus setelah Juni.
        $this->setting('leave.carry_over_max', '5');
        $this->assertSame(5.0, $balances->one($senior, $type, 2027, CarbonImmutable::parse('2027-02-01'))['carried']);
        $this->assertSame(0.0, $balances->one($senior, $type, 2027, CarbonImmutable::parse('2027-08-01'))['carried']);

        // Pengajuan melebihi saldo ditolak; Baru belum berhak sama sekali.
        $user = $this->staffUser('Baru', 'baru@paketpas.test');
        $fresh->update(['user_id' => $user->id]);
        $this->actingAs($user)->post(route('admin.self-service.store', 'leave'), [
            'leave_type_id' => $type->id, 'start_date' => '2026-11-20', 'end_date' => '2026-11-20', 'reason' => 'Urusan',
        ])->assertSessionHasErrors('leave_type_id');

        // Jenis tanpa saldo (izin) tetap bisa; hari Minggu tidak dihitung.
        $izin = LeaveType::where('code', 'IZ')->first();
        $this->post(route('admin.self-service.store', 'leave'), [
            'leave_type_id' => $izin->id, 'start_date' => '2026-11-07', 'end_date' => '2026-11-09', 'reason' => 'Pulang kampung',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2.0, AttendanceLeave::where('employee_id', $fresh->id)->first()->days_taken);

        $this->actingAs($this->admin)->getJson(route('admin.leave-balances.index', ['year' => 2026]), self::NEXT)->assertOk()
            ->assertJsonPath('view', 'admin.leave-balances.index')
            ->assertJsonPath('data.typeId', $type->id);
    }

    public function test_overtime_weighting_follows_pp_35_2021(): void
    {
        $calc = app(OvertimeCalculator::class);

        // Hari kerja: jam 1 = 1,5x, berikutnya 2x.
        $this->assertSame(1.5, $calc->weighted(1, false, true));
        $this->assertSame(5.5, $calc->weighted(3, false, true));
        // Hari libur, 6 hari kerja: 7 jam 2x, jam ke-8 3x, ke-9 dst 4x.
        $this->assertSame(14.0 + 3.0 + 4.0, $calc->weighted(9, true, true));
        // Hari libur, 5 hari kerja: 8 jam 2x, jam ke-9 3x.
        $this->assertSame(16.0 + 3.0, $calc->weighted(9, true, false));
    }

    public function test_overtime_reimbursement_loan_and_thr_flow_into_payroll(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00'));
        $rina = $this->employee(['joined_at' => '2026-04-01']);
        $this->profile($rina);
        $this->attendOctober($rina);
        // Lembur 2 Okt: tap pulang 19:30, diajukan 17:00–20:00 -> dibatasi 2,5 jam.
        $rina->punches()->where('punched_at', CarbonImmutable::parse('2026-10-02 17:00'))->update(['punched_at' => '2026-10-02 19:30:00']);

        $this->actingAs($this->admin)->post(route('admin.overtimes.store'), [
            'employee_id' => $rina->id, 'date' => '2026-10-02', 'start_time' => '17:00', 'end_time' => '20:00',
            'compensation' => 'paid', 'reason' => 'Stok opname',
        ])->assertSessionHasNoErrors();
        $this->assertSame(ApprovalFlow::APPROVED, OvertimeRequest::firstOrFail()->status);

        // Lembur di atas batas harian ditolak.
        $this->post(route('admin.overtimes.store'), [
            'employee_id' => $rina->id, 'date' => '2026-10-05', 'start_time' => '17:00', 'end_time' => '23:00',
            'compensation' => 'paid', 'reason' => 'x',
        ])->assertSessionHasErrors('end_time');

        // Reimbursement ikut gaji + kasbon 3x cicilan mulai Oktober.
        ReimbursementType::ensureDefaults();
        $this->post(route('admin.reimbursements.store'), [
            'employee_id' => $rina->id, 'reimbursement_type_id' => ReimbursementType::first()->id,
            'expense_date' => '2026-10-10', 'amount' => 150000, 'description' => 'Obat', 'payout' => 'payroll',
        ])->assertSessionHasNoErrors();
        $this->post(route('admin.employee-loans.store'), [
            'employee_id' => $rina->id, 'kind' => 'kasbon', 'principal' => 1000000, 'installments' => 3,
            'start_period' => '2026-10', 'reason' => 'Biaya sekolah',
        ])->assertSessionHasNoErrors();
        $loan = EmployeeLoan::firstOrFail();
        $this->assertSame([333333.0, 333333.0, 333334.0], $loan->schedule->pluck('amount')->all());

        // Proses gaji Oktober dengan THR (hari raya 10 Okt, masa kerja 6 bulan).
        $this->post(route('admin.payroll.store'), ['period' => '2026-10', 'thr_date' => '2026-10-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $slip = $run->payslips()->with('lines')->firstOrFail();
        $lines = $slip->lines->keyBy('code');

        // Upah sejam 5.190.000 / 173 = 30.000; 2,5 jam -> 1,5 + 1,5x2 = 4,5 jam tertimbang.
        $this->assertSame(135000.0, (float) $lines['overtime']->line_amount);
        $this->assertSame(4.5, (float) $slip->overtime_pay_hours);
        $this->assertSame(150000.0, (float) $lines->first(fn ($l) => str_starts_with($l->code, 'reimbursement:'))->line_amount);
        $this->assertSame(333333.0, (float) $lines->first(fn ($l) => str_starts_with($l->code, 'loan:'))->line_amount);
        $this->assertSame(round(5_190_000 * 6 / 12), (float) $lines['thr']->line_amount);
        $this->assertSame(2595000.0, (float) $slip->thr_amount);

        // Hitung ulang tidak menggandakan; reimbursement tertempel ke proses ini.
        $this->post(route('admin.payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->assertSame(1, $run->payslips()->first()->lines()->where('code', 'like', 'loan:%')->count());
        $this->assertSame($run->id, Reimbursement::first()->payroll_run_id);

        // Setujui lalu bayar: reimbursement & cicilan pertama lunas.
        $this->post(route('admin.payroll.approve', $run))->assertSessionHasNoErrors();
        $this->post(route('admin.payroll.pay', $run), ['pay_date' => '2026-11-01'])->assertSessionHasNoErrors();
        $this->assertNotNull(Reimbursement::first()->paid_at);
        $this->assertNotNull($loan->schedule()->where('number', 1)->first()->paid_at);
        $this->assertSame(ApprovalFlow::APPROVED, $loan->fresh()->status);

        // Dua cicilan sisanya dibayar tunai -> lunas.
        foreach ($loan->schedule()->whereNull('paid_at')->get() as $installment) {
            $this->post(route('admin.employee-loans.installments.pay', [$loan, $installment]))->assertSessionHasNoErrors();
        }
        $this->assertSame(EmployeeLoan::PAID_OFF, $loan->fresh()->status);

        // Jurnal: piutang karyawan kembali nol (cair 1 juta, dipotong gaji + tunai).
        $receivable = \App\Models\JournalLine::query()
            ->where('account_id', app(\App\Accounting\AccountChart::class)->id('employee_receivable'))
            ->selectRaw('SUM(debit) - SUM(credit) as balance')->value('balance');
        $this->assertEqualsWithDelta(0.0, (float) $receivable, 0.001);
        $reimburse = \App\Models\JournalLine::query()
            ->where('account_id', app(\App\Accounting\AccountChart::class)->id('reimbursement_expense'))->sum('debit');
        $this->assertEqualsWithDelta(150000.0, (float) $reimburse, 0.001);

        // Halaman daftar terbuka sebagai JSON untuk Next.
        foreach (['admin.overtimes.index' => ['month' => '2026-10'], 'admin.reimbursements.index' => [], 'admin.employee-loans.index' => [],
            'admin.attendance-corrections.index' => [], 'admin.leave-types.index' => [], 'admin.shift-patterns.index' => [],
            'admin.hr-requests.index' => ['tab' => 'all']] as $route => $query) {
            $this->getJson(route($route, $query), self::NEXT)->assertOk();
        }
        $this->getJson(route('admin.overtimes.index', ['month' => '2026-10', 'tab' => 'recap']), self::NEXT)->assertOk()
            ->assertJsonPath('data.recap.data.0.weighted_hours', 4.5);
        $this->getJson(route('admin.employee-loans.show', $loan), self::NEXT)->assertOk()->assertJsonPath('data.loan.code', $loan->code);
    }

    public function test_overtime_without_request_uses_punches_when_allowed(): void
    {
        $this->setting('overtime.require_request', '0');
        $rina = $this->employee();
        $this->punch($rina, '2026-11-02 07:50', '2026-11-02 18:20');
        $days = app(\App\Services\Attendance\AttendanceCalculator::class)->range(collect([$rina]), CarbonImmutable::parse('2026-11-02'), CarbonImmutable::parse('2026-11-02'));

        // 80 menit lewat jam pulang, dibulatkan ke bawah per 30 menit = 60 menit.
        $result = app(OvertimeCalculator::class)->forPeriod(collect([$rina]), $days, CarbonImmutable::parse('2026-11-02'), CarbonImmutable::parse('2026-11-02'));
        $this->assertSame(1.0, $result[$rina->id]['workday_hours']);
    }

    public function test_compensation_leave_from_overtime(): void
    {
        LeaveType::ensureDefaults();
        $rina = $this->employee();

        $this->actingAs($this->admin)->post(route('admin.overtimes.store'), [
            'employee_id' => $rina->id, 'date' => '2026-11-01', 'start_time' => '08:00', 'end_time' => '12:00',
            'compensation' => 'leave', 'reason' => 'Bongkar kontainer hari Minggu',
        ])->assertSessionHasNoErrors();

        $compensation = LeaveType::where('system_key', LeaveType::SYSTEM_COMPENSATION)->first();
        // 4 jam / 8 jam per hari = 0,5 hari cuti pengganti.
        $this->assertSame(0.5, app(LeaveBalances::class)->one($rina, $compensation, 2026)['remaining']);

        $overtime = OvertimeRequest::firstOrFail();
        $this->post(route('admin.hr-requests.cancel', ['overtime', $overtime->id]))->assertSessionHasNoErrors();
        $this->assertSame(0.0, app(LeaveBalances::class)->one($rina, $compensation, 2026)['remaining']);
    }
}
