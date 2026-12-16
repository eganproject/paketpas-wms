<?php

namespace Tests\Feature\Hris;

use App\Models\JobPosition;

/**
 * Saringan halaman daftar HRIS yang dipakai FilterBar: bulan (termasuk hari
 * terakhir bulan itu) dan jabatan.
 */
class HrisListFiltersTest extends HrisTestCase
{
    public function test_corrections_filter_by_month_edges_and_position(): void
    {
        $picker = JobPosition::create(['name' => 'Picker']);
        $driver = JobPosition::create(['name' => 'Driver']);
        $rina = $this->staff('Rina Gudang', null, ['job_position_id' => $picker->id]);
        $dodi = $this->staff('Dodi Kurir', null, ['job_position_id' => $driver->id]);

        // Bulan lalu penuh (koreksi hanya boleh untuk hari lalu) + hari pertama bulan ini.
        $month = now()->subMonthNoOverflow()->startOfMonth();
        $this->actingAs($this->admin);
        foreach ([[$rina, $month->toDateString()], [$rina, $month->copy()->endOfMonth()->toDateString()], [$dodi, $month->copy()->addDays(14)->toDateString()], [$rina, now()->startOfMonth()->toDateString()]] as [$employee, $date]) {
            $this->post(route('admin.attendance-corrections.store'), [
                'employee_id' => $employee->id, 'date' => $date, 'check_in' => '08:00', 'check_out' => '17:00', 'reason' => 'Lupa tap',
            ])->assertSessionHasNoErrors();
        }

        $all = $this->getJson(route('admin.attendance-corrections.index', ['month' => $month->format('Y-m')]), self::NEXT)->assertOk();
        $this->assertSame(3, $all->json('data.corrections.meta.total'));
        $this->assertEqualsCanonicalizing(['Driver', 'Picker'], array_column($all->json('data.positions'), 'name'));

        $pickers = $this->getJson(route('admin.attendance-corrections.index', ['month' => $month->format('Y-m'), 'position' => $picker->id]), self::NEXT)->assertOk();
        $this->assertSame(2, $pickers->json('data.corrections.meta.total'));
    }
}
