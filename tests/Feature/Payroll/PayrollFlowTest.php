<?php

namespace Tests\Feature\Payroll;

use App\Billing\ModuleAccess;
use App\Models\AppSetting;
use App\Models\JournalEntry;
use App\Models\Employee;
use App\Models\EmployeePayroll;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\PayrollTaxBracket;
use App\Models\Payslip;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Payroll\PayrollJournal;
use App\Tenancy\TenantProvisioner;
use Carbon\CarbonImmutable;
use Tests\Feature\Attendance\AttendanceTestCase;
use Tests\Feature\Billing\InteractsWithBilling;

/**
 * Alur penggajian ujung ke ujung: profil gaji → proses gaji dari absensi →
 * ubah slip → setujui → bayar, plus saklar modul, izin, dan isolasi klien.
 */
class PayrollFlowTest extends AttendanceTestCase
{
    use InteractsWithBilling;

    private const NEXT = ['X-Paketpas-Client' => 'next', 'Accept' => 'application/json'];

    /** Hadir setiap hari kerja Oktober 2026 kecuali tanggal yang disebut. */
    private function attendOctober(Employee $employee, array $skip = []): void
    {
        $date = CarbonImmutable::parse('2026-10-01');

        while ($date->month === 10) {
            if (! $date->isSunday() && ! in_array($date->day, $skip, true)) {
                $employee->punches()->create(['source' => 'machine', 'punched_at' => $date->setTime(7, 55), 'machine_pin' => '1']);
                $employee->punches()->create(['source' => 'machine', 'punched_at' => $date->setTime(17, 5), 'machine_pin' => '1']);
            }
            $date = $date->addDay();
        }
    }

    private function profile(Employee $employee, array $data = []): void
    {
        $this->actingAs($this->admin)->put(route('admin.payroll-employees.update', $employee), $data + [
            'pay_basis' => 'monthly',
            'base_salary' => 5_400_000,
            'ptkp_status' => 'TK/0',
            'is_taxable' => true,
            'bpjs_kesehatan' => true,
            'bpjs_ketenagakerjaan' => true,
            'bpjs_pension' => true,
            'bank_name' => 'BCA',
            'bank_account_number' => '1234567890',
            'is_active' => true,
        ])->assertRedirect(route('admin.payroll-employees.index'))->assertSessionHasNoErrors();
    }

    public function test_full_monthly_flow_from_attendance_to_paid(): void
    {
        // Alur ini menguji isian lembur manual per slip.
        AppSetting::put('payroll.overtime_source', 'manual');
        AppSetting::put('payroll.late_deduction', 'per_occurrence');
        AppSetting::put('payroll.late_deduction_amount', '25000');

        $rina = $this->employee();
        $this->attendOctober($rina, skip: [5, 6]);
        // Satu hari telat 20 menit.
        $rina->punches()->where('punched_at', '2026-10-07 07:55:00')->update(['punched_at' => '2026-10-07 08:20:00']);
        $this->profile($rina);

        $meal = PayrollComponent::create(['code' => 'makan', 'name' => 'Uang makan', 'kind' => 'earning', 'calculation' => 'per_present_day',
            'default_amount' => 20_000, 'is_taxable' => true, 'applies_to_all' => true, 'is_active' => true]);
        $this->assertNotNull($meal->id);

        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->assertSame('2026-10-01', $run->period_start->format('Y-m-d'));
        $this->assertSame(1, $run->employees_count);

        $slip = Payslip::with('lines')->firstOrFail();
        // Oktober 2026: 27 hari kerja Senin–Sabtu; 2 tidak hadir.
        $this->assertSame(27, $slip->period_workdays);
        $this->assertSame(25, $slip->present_days);
        $this->assertSame(2, $slip->absent_days);
        $this->assertSame(1, $slip->late_count);
        $this->assertSame(400_000.0, (float) $slip->lines->firstWhere('code', 'absence')->line_amount); // 5.400.000/27 × 2
        $this->assertSame(25_000.0, (float) $slip->lines->firstWhere('code', 'late')->line_amount);
        $this->assertSame(500_000.0, (float) $slip->lines->firstWhere('code', 'component:makan')->line_amount);
        $this->assertNotNull($slip->lines->firstWhere('code', 'jht_employee'));

        // Lembur & bonus manual, lalu hitung ulang slip.
        $this->actingAs($this->admin)->put(route('admin.payroll.payslips.update', [$run, $slip]), [
            'overtime_days' => 1, 'overtime_hours' => 1,
            'manual_lines' => [['kind' => 'earning', 'label' => 'Bonus target', 'amount' => 300_000, 'is_taxable' => true]],
        ])->assertSessionHasNoErrors();
        $slip->refresh()->load('lines');
        $this->assertSame(300_000.0, (float) $slip->lines->firstWhere('label', 'Bonus target')->line_amount);
        $this->assertNotNull($slip->lines->firstWhere('code', 'overtime'));

        // Hitung ulang seluruh proses tetap menyimpan isian manual.
        $this->actingAs($this->admin)->post(route('admin.payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->assertSame(300_000.0, (float) Payslip::firstOrFail()->manual_lines[0]['amount']);

        // Setujui: terkunci.
        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $run))->assertSessionHas('success');
        $this->assertSame(PayrollRun::APPROVED, $run->fresh()->status);
        $this->actingAs($this->admin)->post(route('admin.payroll.recalculate', $run))->assertSessionHas('error');
        $this->actingAs($this->admin)->put(route('admin.payroll.payslips.update', [$run, $slip]), ['overtime_hours' => 0])->assertSessionHas('error');
        $this->actingAs($this->admin)->delete(route('admin.payroll.destroy', $run))->assertSessionHas('error');

        // Unduhan.
        $this->actingAs($this->admin)->get(route('admin.payroll.slips', $run))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->admin)->get(route('admin.payroll.payslips.pdf', [$run, $slip]))->assertOk();
        foreach (['admin.payroll.export', 'admin.payroll.bank', 'admin.payroll.bpjs', 'admin.payroll.tax'] as $route) {
            $this->actingAs($this->admin)->get(route($route, $run))->assertOk();
        }

        // Buka kembali lalu setujui lagi, lalu bayar.
        $this->actingAs($this->admin)->post(route('admin.payroll.reopen', $run))->assertSessionHas('success');
        $this->assertSame(PayrollRun::DRAFT, $run->fresh()->status);
        $this->actingAs($this->admin)->post(route('admin.payroll.pay', $run), ['pay_date' => '2026-11-01'])->assertSessionHas('error');
        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $run))->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.payroll.pay', $run), ['pay_date' => '2026-11-01'])->assertSessionHas('success');
        $this->assertSame(PayrollRun::PAID, $run->fresh()->status);
        $this->actingAs($this->admin)->post(route('admin.payroll.reopen', $run))->assertSessionHas('error');

        // Jurnal seimbang.
        $lines = app(PayrollJournal::class)->accrualLines($run);
        $this->assertEqualsWithDelta(array_sum(array_column($lines, 'debit')), array_sum(array_column($lines, 'credit')), 0.001);
        $net = collect($lines)->firstWhere('account', 'salaries_payable')['credit'];
        $this->assertEqualsWithDelta((float) $run->fresh()->total_net_pay, $net, 0.001);
    }

    public function test_one_run_per_period_and_employees_without_profile_are_skipped(): void
    {
        $rina = $this->employee();
        $this->employee(['name' => 'Tanpa Profil']);
        $this->profile($rina);

        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10']);
        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasErrors('period');
        $this->assertSame(1, PayrollRun::count());
        $this->assertSame(['Rina Marlina'], Payslip::pluck('employee_name')->all());

        $page = $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll.index'))->assertOk();
        $this->assertSame(1, $page->json('data.setup.employees_without_profile'));
    }

    public function test_december_uses_year_to_date_from_approved_runs(): void
    {
        AppSetting::put('payroll.absence_deduction', 'none');
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00:00'));
        $rina = $this->employee();
        $this->profile($rina, ['base_salary' => 10_000_000]);

        foreach (['2026-11', '2026-12'] as $period) {
            $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => $period])->assertSessionHasNoErrors();
        }

        $november = PayrollRun::where('period', '2026-11')->firstOrFail();
        $december = PayrollRun::where('period', '2026-12')->firstOrFail();
        $this->assertFalse(Payslip::where('payroll_run_id', $november->id)->firstOrFail()->is_final_period);
        $this->assertTrue(Payslip::where('payroll_run_id', $december->id)->firstOrFail()->is_final_period);

        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $november))->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.payroll.recalculate', $december));

        $slip = Payslip::with('lines')->where('payroll_run_id', $december->id)->firstOrFail();
        $this->assertNull($slip->ter_rate);
        $nov = Payslip::where('payroll_run_id', $november->id)->firstOrFail();
        $this->assertSame((float) $nov->pph21_amount, (float) $slip->lines->firstWhere('code', 'annual_withheld')->line_amount);
        $this->assertSame($nov->gross_pay + $slip->gross_pay, (float) $slip->lines->firstWhere('code', 'annual_gross')->line_amount);

        // November tidak bisa dibuka kembali selama Desember sudah disetujui.
        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $december))->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.payroll.reopen', $november))->assertSessionHas('error');
    }

    public function test_tax_table_can_be_customised_and_reset(): void
    {
        $this->actingAs($this->admin)->put(route('admin.payroll-tax.update', 'pasal17'), ['rows' => [
            ['upper_limit' => 100, 'rate' => 5], ['upper_limit' => 50, 'rate' => 10], ['upper_limit' => null, 'rate' => 20],
        ]])->assertSessionHasErrors('rows.1.upper_limit');

        $this->actingAs($this->admin)->put(route('admin.payroll-tax.update', 'pasal17'), ['rows' => [
            ['upper_limit' => 50_000_000, 'rate' => 5], ['upper_limit' => null, 'rate' => 20],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(2, PayrollTaxBracket::where('table_code', 'pasal17')->count());

        $page = $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll-tax.index'))->assertOk();
        $pasal17 = collect($page->json('data.tables'))->firstWhere('code', 'pasal17');
        $this->assertTrue($pasal17['is_custom']);
        $this->assertCount(2, $pasal17['rows']);
        $this->assertCount(44, collect($page->json('data.tables'))->firstWhere('code', 'ter_a')['rows']);

        $this->actingAs($this->admin)->post(route('admin.payroll-tax.reset'), ['table' => 'pasal17'])->assertSessionHasNoErrors();
        $this->assertSame(0, PayrollTaxBracket::count());
    }

    public function test_components_crud_and_assignment(): void
    {
        $this->actingAs($this->admin)->post(route('admin.payroll-components.store'), [
            'name' => 'Tunjangan Jabatan', 'kind' => 'earning', 'calculation' => 'fixed', 'default_amount' => 500_000, 'is_fixed' => true, 'is_taxable' => true,
        ])->assertSessionHasNoErrors();
        $component = PayrollComponent::firstOrFail();
        $this->assertSame('tunjangan_jabatan', $component->code);
        $this->assertTrue($component->is_fixed);

        $this->actingAs($this->admin)->post(route('admin.payroll-components.store'), [
            'name' => 'Tunjangan Jabatan', 'kind' => 'earning', 'calculation' => 'percent_of_base', 'default_amount' => 150,
        ])->assertSessionHasErrors();

        $rina = $this->employee();
        $this->profile($rina, ['components' => [['payroll_component_id' => $component->id, 'amount' => 750_000]]]);
        $this->assertSame(750_000.0, (float) $rina->payrollComponents()->firstOrFail()->component_amount);

        $edit = $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll-employees.edit', $rina))->assertOk();
        $this->assertEquals(750000, $edit->json('data.assigned.'.$component->id));

        $this->actingAs($this->admin)->delete(route('admin.payroll-components.destroy', $component))->assertSessionHasNoErrors();
        $this->assertSame(0, $rina->payrollComponents()->count());
    }

    public function test_employee_with_payslip_cannot_be_deleted(): void
    {
        $rina = $this->employee();
        $rina->punches()->delete();
        $this->profile($rina);
        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10']);

        $this->actingAs($this->admin)->delete(route('admin.employees.destroy', $rina))->assertSessionHas('error');
        $this->assertTrue(Employee::whereKey($rina->id)->exists());
    }

    public function test_permissions_are_enforced(): void
    {
        $role = Role::create(['name' => 'HR', 'slug' => 'hr']);
        $role->permissions()->sync(Permission::whereIn('slug', ['payroll.view', 'employees.view'])->pluck('id'));
        $hr = User::factory()->create(['role_id' => $role->id]);
        $rina = $this->employee();

        $this->actingAs($hr)->get(route('admin.payroll.index'))->assertOk();
        $this->actingAs($hr)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertForbidden();
        $this->actingAs($hr)->get(route('admin.payroll-employees.edit', $rina))->assertForbidden();
        $this->actingAs($hr)->post(route('admin.payroll-components.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($hr)->put(route('admin.payroll-tax.update', 'ter_a'), ['rows' => []])->assertForbidden();

        // Kelola gaji tanpa izin melihat gaji: ditolak (PermissionDependencies).
        $role->permissions()->sync(Permission::whereIn('slug', ['payroll.view', 'payroll.manage'])->pluck('id'));
        $this->profile($rina);
        $this->actingAs($hr->fresh())->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertForbidden();

        $role->permissions()->sync(Permission::whereIn('slug', ['payroll.view', 'payroll.manage', 'fields.salary'])->pluck('id'));
        $this->actingAs($hr->fresh())->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->actingAs($hr->fresh())->post(route('admin.payroll.approve', $run))->assertForbidden();
        $this->actingAs($hr->fresh())->get(route('admin.payroll.bank', $run))->assertOk();

        // Hanya lihat: status & daftar tampil, nominal gaji dan unduhan tidak.
        $viewer = User::factory()->create(['role_id' => Role::create(['name' => 'Lihat', 'slug' => 'lihat'])->id]);
        $viewer->role->permissions()->sync(Permission::whereIn('slug', ['payroll.view'])->pluck('id'));
        $json = $this->actingAs($viewer)->withHeaders(self::NEXT)->get(route('admin.payroll.show', $run))->assertOk()->json('data');
        $this->assertSame($run->code, $json['run']['code']);
        $this->assertArrayNotHasKey('total_net_pay', $json['run']);
        $this->assertArrayNotHasKey('net_pay', $json['payslips'][0]);
        $this->assertArrayNotHasKey('line_amount', $json['payslips'][0]['lines'][0]);
        $this->assertSame([], $json['journal']['accrual']);
        $this->actingAs($viewer)->get(route('admin.payroll.bank', $run))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.payroll.slips', $run))->assertForbidden();

        $nobody = User::factory()->create(['role_id' => Role::create(['name' => 'Kosong', 'slug' => 'kosong'])->id]);
        $this->actingAs($nobody)->get(route('admin.payroll.index'))->assertForbidden();
    }

    public function test_module_needs_payroll_and_attendance_and_data_stays_per_tenant(): void
    {
        // Data tenant #1 dibuat dulu, sebelum masuk sebagai klien lain.
        $rina = $this->employee();
        $this->profile($rina);
        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10']);
        $run = PayrollRun::firstOrFail();

        $client = app(TenantProvisioner::class)->create('Klien B', 'klien-b', 'Admin B', 'b@contoh.test', 'rahasia123');
        $tenant = $client['tenant'];
        $adminB = $client['admin'];

        // Paket hanya Absensi: Penggajian tertutup.
        $this->subscribe($tenant, $this->plan(['modules' => [ModuleAccess::ATTENDANCE]]));
        $this->assertFalse(app(ModuleAccess::class)->enabled($tenant->id, ModuleAccess::PAYROLL));
        $this->actingAs($adminB)->get(route('admin.payroll.index'))->assertForbidden();
        $this->actingAs($adminB)->withHeaders(self::NEXT)->get(route('admin.payroll-employees.index'))->assertForbidden();

        // Penggajian dibuka manual tapi Absensi dimatikan: tetap tertutup.
        $tenant->forceFill(['module_overrides' => [ModuleAccess::PAYROLL => true, ModuleAccess::ATTENDANCE => false]])->save();
        app(ModuleAccess::class)->forget();
        $this->assertFalse(app(ModuleAccess::class)->enabled($tenant->id, ModuleAccess::PAYROLL));

        $tenant->forceFill(['module_overrides' => [ModuleAccess::PAYROLL => true, ModuleAccess::ATTENDANCE => true]])->save();
        app(ModuleAccess::class)->forget();
        $this->actingAs($adminB)->get(route('admin.payroll.index'))->assertOk();
        $this->actingAs($adminB)->get(route('admin.payroll.show', $run))->assertNotFound();
        $this->actingAs($adminB)->get(route('admin.payroll-employees.edit', $rina))->assertNotFound();
        $list = $this->actingAs($adminB)->withHeaders(self::NEXT)->get(route('admin.payroll.index'))->assertOk();
        $this->assertSame([], $list->json('data.runs.data'));
    }

    public function test_next_pages_return_expected_shape(): void
    {
        $rina = $this->employee();
        $this->attendOctober($rina);
        $this->profile($rina);
        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10']);
        $run = PayrollRun::firstOrFail();

        $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll.index'))->assertOk()
            ->assertJsonPath('view', 'admin.payroll.index')
            ->assertJsonStructure(['data' => ['runs' => ['data' => [['id', 'code', 'period', 'period_label', 'status', 'status_label', 'total_net_pay']], 'meta'],
                'years', 'suggestedPeriod', 'setup', 'config' => ['bpjs_kesehatan', 'programs', 'pph21_method']]]);

        $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll.show', $run))->assertOk()
            ->assertJsonPath('view', 'admin.payroll.show')
            ->assertJsonStructure(['data' => ['run' => ['id', 'period_label', 'status'], 'payslips' => [['id', 'employee_name', 'net_pay', 'lines' => [['group', 'code', 'label', 'line_amount']]]],
                'summary', 'journal' => ['available', 'accrual'], 'periodOpen']]);

        $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll-employees.index'))->assertOk()
            ->assertJsonStructure(['data' => ['employees' => ['data' => [['id', 'name', 'payroll' => ['base_salary', 'ptkp_status', 'pay_basis_label']]]], 'counts']]);

        $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll-employees.edit', $rina))->assertOk()
            ->assertJsonStructure(['data' => ['employee', 'profile', 'components', 'assigned', 'options' => ['ptkp', 'bases', 'tax_methods'], 'defaultTaxMethod']]);

        $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.payroll-components.index'))->assertOk()
            ->assertJsonStructure(['data' => ['components', 'kinds', 'calculations', 'settings', 'labels']]);
    }

    public function test_settings_page_switches_bpjs_and_tax_off(): void
    {
        $rina = $this->employee();
        $this->profile($rina);

        $page = $this->actingAs($this->admin)->withHeaders(self::NEXT)->get(route('admin.settings.index'))->assertOk()->json('data');
        $this->assertContains('payroll', collect($page['modules'])->pluck('key')->all());

        $this->actingAs($this->admin)->put(route('admin.settings.update', 'payroll'), ['settings' => [
            'payroll.bpjs_kesehatan' => false,
            'payroll.bpjs_ketenagakerjaan' => false,
            'payroll.pph21' => false,
        ]])->assertSessionHasNoErrors();

        $config = app(\App\Payroll\PayrollConfig::class);
        $this->assertFalse($config->bool('payroll.bpjs_kesehatan'));
        $this->assertFalse($config->bool('payroll.pph21'));

        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $slip = PayrollRun::firstOrFail()->payslips()->firstOrFail();
        $this->assertEquals(0, $slip->employee_bpjs);
        $this->assertEquals(0, $slip->employer_bpjs);
        $this->assertEquals(0, $slip->pph21_amount);
    }

    public function test_approve_and_pay_post_journals_to_accounting(): void
    {
        $rina = $this->employee();
        $this->attendOctober($rina);
        $this->profile($rina, ['base_salary' => 10_000_000]);
        PayrollComponent::create(['code' => 'koperasi', 'name' => 'Iuran koperasi', 'kind' => 'deduction', 'calculation' => 'fixed',
            'default_amount' => 50_000, 'is_taxable' => false, 'applies_to_all' => true, 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->assertSame(0, JournalEntry::count());

        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $run))->assertSessionHas('success');
        $accrual = JournalEntry::with('lines.account')->where('purpose', 'accrual')->sole();
        $this->assertSame($run->getMorphClass(), $accrual->source_type);
        $this->assertEqualsWithDelta((float) $accrual->lines->sum('debit'), (float) $accrual->lines->sum('credit'), 0.001);
        $byKey = $accrual->lines->groupBy(fn ($l) => $l->account->system_key);
        $run->refresh();
        $this->assertEqualsWithDelta((float) $run->total_net_pay, (float) $byKey['salaries_payable']->sum('credit'), 0.001);
        $this->assertEqualsWithDelta((float) $run->total_pph21, (float) $byKey['pph21_payable']->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(50_000, (float) $byKey['payroll_deductions_payable']->sum('credit'), 0.001);
        $this->assertGreaterThan(0, (float) $byKey['bpjs_expense']->sum('debit'));

        // Buka kembali: jurnal pengakuan dihapus; setujui lagi: dibuat ulang (tidak dobel).
        $this->actingAs($this->admin)->post(route('admin.payroll.reopen', $run))->assertSessionHas('success');
        $this->assertSame(0, JournalEntry::count());
        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $run))->assertSessionHas('success');
        $this->assertSame(1, JournalEntry::count());

        $this->actingAs($this->admin)->post(route('admin.payroll.pay', $run), ['pay_date' => '2026-11-01'])->assertSessionHas('success');
        $payment = JournalEntry::with('lines.account')->where('purpose', 'payment')->sole();
        $this->assertSame('2026-11-01', $payment->date->format('Y-m-d'));
        $this->assertEqualsWithDelta((float) $run->total_net_pay, (float) $payment->lines->firstWhere('account.system_key', 'cash')->credit, 0.001);
    }

    public function test_payroll_works_without_accounting_module(): void
    {
        $tenant = \App\Models\Tenant::findOrFail(1);
        $tenant->forceFill(['module_overrides' => [ModuleAccess::ACCOUNTING => false]])->save();
        app(ModuleAccess::class)->forget();

        $rina = $this->employee();
        $this->attendOctober($rina);
        $this->profile($rina);
        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $run))->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.payroll.pay', $run), ['pay_date' => '2026-11-01'])->assertSessionHas('success');
        $this->assertSame(0, JournalEntry::count());
        $this->assertFalse(app(PayrollJournal::class)->available());

        // Akuntansi dinyalakan belakangan: gaji yang sudah disetujui & dibayar
        // ikut dijurnal oleh penyusul jurnal terjadwal (dan tombol Jurnal Ulang).
        $tenant->forceFill(['module_overrides' => [ModuleAccess::ACCOUNTING => true]])->save();
        app(ModuleAccess::class)->forget();
        $this->artisan('accounting:catch-up')->assertSuccessful();

        $this->assertSame(1, JournalEntry::where('purpose', 'accrual')->count());
        $this->assertSame(1, JournalEntry::where('purpose', 'payment')->count());
        $this->assertEqualsWithDelta((float) $run->fresh()->total_net_pay,
            (float) JournalEntry::where('purpose', 'payment')->firstOrFail()->total, 0.001);

        // Sekali saja: putaran berikutnya tidak membuat apa pun lagi.
        $this->artisan('accounting:catch-up')->assertSuccessful();
        $this->assertSame(2, JournalEntry::count());
    }

    public function test_run_with_negative_net_pay_cannot_be_approved(): void
    {
        // Tidak hadir sebulan penuh: potongan absen + BPJS melebihi gaji.
        $rina = $this->employee();
        $this->profile($rina);
        $this->actingAs($this->admin)->post(route('admin.payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::firstOrFail();
        $this->assertLessThan(0, (float) Payslip::firstOrFail()->net_pay);

        $this->actingAs($this->admin)->post(route('admin.payroll.approve', $run))->assertSessionHas('error');
        $this->assertSame(PayrollRun::DRAFT, $run->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
    }
}
