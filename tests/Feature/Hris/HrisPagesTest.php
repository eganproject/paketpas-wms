<?php

namespace Tests\Feature\Hris;

use App\Models\AttendanceLeave;
use App\Models\LeaveType;
use App\Models\ShiftPattern;

/**
 * Halaman Next.js HRIS: bentuk JSON yang dibaca React, izin, dan menu.
 */
class HrisPagesTest extends HrisTestCase
{
    public function test_pages_return_the_keys_react_reads(): void
    {
        $boss = $this->staff('Budi Atasan');
        $rina = $this->staff('Rina Gudang', $boss);
        ShiftPattern::create(['name' => '2-2', 'cycle' => [$this->shift->id, $this->shift->id, null, null], 'is_active' => true]);
        LeaveType::ensureDefaults();
        $monday = now()->next('Monday')->addWeek()->toDateString();
        $this->actingAs($rina->user)->post(route('admin.self-service.store', 'leave'), [
            'leave_type_id' => LeaveType::query()->where('code', 'IZ')->value('id'),
            'start_date' => $monday, 'end_date' => $monday, 'reason' => 'Urus dokumen',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin);
        $pages = [
            ['admin.hr-requests.index', ['tab' => 'all'], ['requests' => ['data' => [['key', 'type', 'employee', 'details', 'approvals', 'can_decide', 'can_cancel']], 'meta'], 'types', 'waitingTotal']],
            ['admin.schedules.index', [], ['rows' => [['employee' => ['id', 'name'], 'days']], 'dates' => [['date', 'label', 'weekday', 'holiday', 'working']], 'shifts', 'patterns', 'positions', 'meta']],
            ['admin.shift-patterns.index', [], ['patterns' => [['id', 'name', 'cycle', 'employees_count']], 'shifts']],
            ['admin.attendance-corrections.index', [], ['corrections' => ['data', 'meta'], 'counts', 'month', 'employees']],
            ['admin.overtimes.index', [], ['tab', 'counts', 'approvedHours', 'month', 'employees', 'positions', 'requests' => ['data', 'meta'], 'rules' => ['require_request', 'min_minutes', 'rounding']]],
            ['admin.leave-types.index', [], ['types' => [['id', 'code', 'name', 'category', 'uses_balance', 'annual_quota', 'leaves_count']], 'categories']],
            ['admin.leave-balances.index', [], ['rows' => ['data' => [['employee', 'balance' => ['entitled', 'used', 'pending', 'remaining']]], 'meta'], 'types', 'typeId', 'year', 'policy']],
            ['admin.reimbursements.index', [], ['reimbursements' => ['data', 'meta'], 'counts', 'totals' => ['pending', 'unpaid'], 'types', 'employees', 'positions']],
            ['admin.employee-loans.index', [], ['loans' => ['data', 'meta'], 'counts', 'outstanding', 'employees', 'positions']],
            ['admin.attendance-leaves.index', [], ['leaves', 'statusCounts', 'leaveTypes', 'positions']],
            ['admin.employees.create', [], ['supervisors', 'patterns', 'employmentStatuses']],
        ];

        foreach ($pages as [$route, $query, $structure]) {
            $this->getJson(route($route, $query), self::NEXT)->assertOk()->assertJsonStructure(['view', 'data' => $structure]);
        }

        // Pengajuan Saya milik karyawan: saldo, jadwal, pengajuan sendiri.
        $this->actingAs($rina->user)->getJson(route('admin.self-service.index'), self::NEXT)->assertOk()
            ->assertJsonStructure(['data' => ['employee', 'approvals', 'features', 'today', 'schedule', 'balances', 'requests' => ['data'], 'leaveTypes', 'shifts', 'payslips']])
            ->assertJsonPath('data.requests.data.0.type', 'leave');

        // Atasan melihat pengajuan bawahan di kotak persetujuannya.
        $this->actingAs($boss->user)->getJson(route('admin.self-service.index'), self::NEXT)->assertOk()
            ->assertJsonPath('data.approvals.0.employee.name', 'Rina Gudang')
            ->assertJsonPath('data.approvals.0.can_decide', true);
    }

    public function test_staff_without_permissions_cannot_open_admin_pages_but_can_open_self_service(): void
    {
        $rina = $this->staff('Rina Gudang');
        $this->actingAs($rina->user);

        foreach (['admin.hr-requests.index', 'admin.schedules.index', 'admin.overtimes.index', 'admin.leave-balances.index', 'admin.reimbursements.index', 'admin.employee-loans.index'] as $route) {
            $this->getJson(route($route), self::NEXT)->assertForbidden();
        }
        $this->getJson(route('admin.self-service.index'), self::NEXT)->assertOk();

        // Menu: Pengajuan Saya ada, Persetujuan HR tidak.
        $labels = collect(\App\Support\Navigation::sections())->flatMap(fn ($s) => collect($s['items'])->pluck('label'));
        $this->assertTrue($labels->contains('Pengajuan Saya'));
        $this->assertFalse($labels->contains('Persetujuan HR'));
    }

    public function test_menu_groups_hris_pages_and_counts_waiting_requests(): void
    {
        $rina = $this->staff('Rina Gudang');
        AttendanceLeave::create([
            'employee_id' => $rina->id, 'type' => 'cuti', 'leave_type_id' => $this->firstLeaveTypeId(), 'start_date' => '2026-12-20', 'end_date' => '2026-12-20',
            'is_half_day' => false, 'status' => 'approved', 'days_taken' => 1,
        ]);
        $this->actingAs($rina->user)->post(route('admin.self-service.store', 'overtime'), [
            'date' => now()->toDateString(), 'start_time' => '17:00', 'end_time' => '19:00', 'compensation' => 'paid', 'reason' => 'Kirim massal',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get(route('admin.hr-requests.index'));
        $section = collect(\App\Support\Navigation::sections())->firstWhere('key', 'attendance');
        $items = collect($section['items'])->keyBy('label');

        $this->assertSame(['Persetujuan HR', 'Kehadiran', 'Jadwal Kerja', 'Cuti & Lembur', 'Karyawan', 'Reimbursement & Kasbon', 'Penggajian'],
            array_values(array_diff($items->keys()->all(), ['Pengajuan Saya'])));
        $this->assertSame(1, $items['Persetujuan HR']['badge']);
        $this->assertSame(['Jadwal Shift', 'Pola Shift', 'Jam Kerja & Libur'], collect($items['Jadwal Kerja']['tabs'])->pluck('label')->all());
    }

    private function firstLeaveTypeId(): int
    {
        LeaveType::ensureDefaults();

        return (int) LeaveType::query()->where('category', 'cuti')->orderBy('sort')->value('id');
    }
}
