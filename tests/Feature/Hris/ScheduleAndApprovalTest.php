<?php

namespace Tests\Feature\Hris;

use App\Hr\ApprovalFlow;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceLeave;
use App\Models\HrApproval;
use App\Models\LeaveType;
use App\Models\ShiftChangeRequest;
use App\Models\ShiftPattern;
use App\Models\WorkSchedule;
use App\Models\WorkShift;
use App\Services\Attendance\AttendanceCalculator;
use Carbon\CarbonImmutable;

/**
 * Jadwal shift (pola + jadwal per tanggal), alur persetujuan berjenjang,
 * koreksi absen, dan tukar shift.
 */
class ScheduleAndApprovalTest extends HrisTestCase
{
    private function night(): WorkShift
    {
        return WorkShift::create([
            'name' => 'Malam', 'start_time' => '22:00', 'end_time' => '06:00',
            'work_days' => [1, 2, 3, 4, 5, 6, 7], 'late_tolerance_minutes' => 5, 'is_active' => true,
        ]);
    }

    private function day(int $employeeId, string $date)
    {
        $employee = \App\Models\Employee::findOrFail($employeeId);

        return app(AttendanceCalculator::class)->range(collect([$employee]), CarbonImmutable::parse($date), CarbonImmutable::parse($date))
            ->get($employeeId)->first();
    }

    public function test_pattern_and_schedule_override_decide_the_shift(): void
    {
        $night = $this->night();
        $pattern = ShiftPattern::create(['name' => '2 pagi 1 malam 1 libur', 'cycle' => [$this->shift->id, $this->shift->id, $night->id, null], 'is_active' => true]);
        $employee = $this->employee(['shift_pattern_id' => $pattern->id, 'pattern_start_date' => '2026-11-01']);

        // 1 Nov pagi, 2 Nov pagi, 3 Nov malam, 4 Nov libur, 5 Nov pagi lagi.
        $this->assertSame('Reguler', $this->day($employee->id, '2026-11-01')->shift->name);
        $this->assertSame('Malam', $this->day($employee->id, '2026-11-03')->shift->name);
        $off = $this->day($employee->id, '2026-11-04');
        $this->assertFalse($off->isWorkday);
        $this->assertSame('libur', $off->status);
        $this->assertTrue($this->day($employee->id, '2026-11-05')->hasShift);
        // Hari libur pola (8 Nov) dan putaran berikutnya (9 Nov pagi, Senin).
        $this->assertFalse($this->day($employee->id, '2026-11-08')->hasShift);
        $this->assertTrue($this->day($employee->id, '2026-11-09')->hasShift);

        // Jadwal per tanggal menimpa pola, lewat halaman Jadwal Shift.
        $this->actingAs($this->admin)->put(route('admin.schedules.update'), [
            'employee_ids' => [$employee->id], 'from' => '2026-11-04', 'to' => '2026-11-04', 'mode' => 'shift', 'work_shift_id' => $night->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Malam', $this->day($employee->id, '2026-11-04')->shift->name);

        $this->put(route('admin.schedules.update'), [
            'employee_ids' => [$employee->id], 'from' => '2026-11-04', 'to' => '2026-11-04', 'mode' => 'reset',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, WorkSchedule::count());

        $this->getJson(route('admin.schedules.index', ['start' => '2026-11-02']), self::NEXT)->assertOk()
            ->assertJsonPath('view', 'admin.schedules.index')
            ->assertJsonPath('data.rows.0.days.2026-11-04.shift_id', null)
            ->assertJsonPath('data.rows.0.days.2026-11-03.label', 'Malam');
    }

    public function test_leave_goes_through_supervisor_then_hr(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00'));
        $boss = $this->staff('Bos Gudang');
        $rina = $this->staff('Rina Marlina', $boss, ['joined_at' => '2025-01-01']);
        LeaveType::ensureDefaults();
        $type = LeaveType::annual();

        // Rina mengajukan sendiri lewat Pengajuan Saya.
        $this->actingAs($rina->user)->post(route('admin.self-service.store', 'leave'), [
            'leave_type_id' => $type->id, 'start_date' => '2027-03-10', 'end_date' => '2027-03-11', 'reason' => 'Acara keluarga',
        ])->assertSessionHasNoErrors();

        $leave = AttendanceLeave::firstOrFail();
        $this->assertSame(ApprovalFlow::PENDING, $leave->status);
        $this->assertSame(2.0, $leave->days_taken);
        $this->assertSame([HrApproval::KIND_SUPERVISOR, HrApproval::KIND_HR], $leave->approvals->pluck('approver_kind')->all());

        // Rina tidak bisa menyetujui sendiri; staf lain juga tidak.
        $this->post(route('admin.hr-requests.approve', ['leave', $leave->id]))->assertSessionHasErrors('status');

        // Atasan menyetujui tingkat 1 dari Pengajuan Saya-nya.
        $this->actingAs($boss->user)->getJson(route('admin.self-service.index'), self::NEXT)->assertOk()
            ->assertJsonPath('data.approvals.0.key', 'leave:'.$leave->id)
            ->assertJsonPath('data.approvals.0.can_decide', true);
        $this->post(route('admin.hr-requests.approve', ['leave', $leave->id]), ['note' => 'Ok'])->assertSessionHasNoErrors();
        $this->assertSame(ApprovalFlow::PENDING, $leave->fresh()->status);
        $this->assertSame(2, $leave->fresh()->current_level);

        // Belum disetujui: hari itu belum dihitung cuti.
        $this->assertNotSame('cuti', $this->day($rina->id, '2027-03-10')->status);

        // HR (admin) menyetujui tingkat terakhir.
        $this->actingAs($this->admin)->getJson(route('admin.hr-requests.index'), self::NEXT)->assertOk()
            ->assertJsonPath('data.requests.data.0.key', 'leave:'.$leave->id);
        $this->post(route('admin.hr-requests.approve', ['leave', $leave->id]))->assertSessionHasNoErrors();
        $this->assertSame(ApprovalFlow::APPROVED, $leave->fresh()->status);
        $this->assertSame('cuti', $this->day($rina->id, '2027-03-10')->status);

        // Saldo cuti tahunan: 12 hari - 2 terpakai.
        $this->actingAs($rina->user)->getJson(route('admin.self-service.index'), self::NEXT)->assertOk()
            ->assertJsonPath('data.balances.0.used', 2)
            ->assertJsonPath('data.balances.0.remaining', 10);
    }

    public function test_without_supervisor_goes_straight_to_hr_and_can_be_rejected(): void
    {
        $rina = $this->staff('Rina Marlina');

        $this->actingAs($rina->user)->post(route('admin.self-service.store', 'correction'), [
            'date' => '2026-11-02', 'check_out' => '17:05', 'reason' => 'Lupa absen pulang',
        ])->assertSessionHasNoErrors();

        $correction = AttendanceCorrection::firstOrFail();
        $this->assertSame([HrApproval::KIND_HR], $correction->approvals->pluck('approver_kind')->all());

        $this->actingAs($this->admin)->post(route('admin.hr-requests.reject', ['correction', $correction->id]), [])->assertSessionHasErrors('reason');
        $this->post(route('admin.hr-requests.reject', ['correction', $correction->id]), ['reason' => 'Tidak ada bukti'])->assertSessionHasNoErrors();
        $this->assertSame(ApprovalFlow::REJECTED, $correction->fresh()->status);
        $this->assertSame(0, $correction->punches()->count());
    }

    public function test_approved_correction_creates_punches_and_revoking_removes_them(): void
    {
        $rina = $this->employee();

        $this->actingAs($this->admin)->post(route('admin.attendance-corrections.store'), [
            'employee_id' => $rina->id, 'date' => '2026-11-02', 'check_in' => '07:58', 'check_out' => '17:02', 'reason' => 'Mesin mati',
        ])->assertSessionHasNoErrors();

        $correction = AttendanceCorrection::firstOrFail();
        $this->assertSame(ApprovalFlow::APPROVED, $correction->status);
        $day = $this->day($rina->id, '2026-11-02');
        $this->assertSame('Hadir', $day->label);
        $this->assertSame('correction', $day->checkIn->source);

        $this->post(route('admin.hr-requests.cancel', ['correction', $correction->id]))->assertSessionHasNoErrors();
        $this->assertSame('tidak_hadir', $this->day($rina->id, '2026-11-02')->status);
    }

    public function test_shift_change_becomes_a_schedule_override(): void
    {
        $night = $this->night();
        $rina = $this->staff('Rina Marlina');
        $this->setting('hr.flow_shift_change', 'auto');

        $this->actingAs($rina->user)->post(route('admin.self-service.store', 'shift_change'), [
            'date' => '2026-11-05', 'to_shift_id' => $night->id, 'reason' => 'Tukar dengan Budi',
        ])->assertSessionHasNoErrors();

        $change = ShiftChangeRequest::firstOrFail();
        $this->assertSame(ApprovalFlow::APPROVED, $change->status);
        $this->assertSame($this->shift->id, $change->from_shift_id);
        $this->assertSame('Malam', $this->day($rina->id, '2026-11-05')->shift->name);

        // Tanggal yang sudah lewat ditolak untuk pengajuan mandiri.
        $this->post(route('admin.self-service.store', 'shift_change'), [
            'date' => '2026-11-01', 'to_shift_id' => $night->id, 'reason' => 'x',
        ])->assertSessionHasErrors('date');
    }

    public function test_self_service_switch_and_unlinked_account(): void
    {
        $rina = $this->staff('Rina Marlina');
        $this->setting('hr.self_service', '0');

        $this->actingAs($rina->user)->get(route('admin.self-service.index'))->assertForbidden();

        $this->setting('hr.self_service', '1');
        $this->actingAs($rina->user)->getJson(route('admin.self-service.index'), self::NEXT)->assertOk()
            ->assertJsonPath('data.employee.name', 'Rina Marlina')
            ->assertJsonStructure(['data' => ['today', 'schedule', 'balances', 'requests' => ['data', 'meta'], 'leaveTypes', 'shifts', 'features']]);

        // Staf tanpa izin HR tidak bisa membuka kotak Pengajuan semua karyawan.
        $this->get(route('admin.hr-requests.index'))->assertForbidden();
    }
}
