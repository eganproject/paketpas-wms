<?php

namespace Tests\Feature\Billing;

use App\Billing\ModuleAccess;
use App\Models\AttendanceDevice;
use App\Models\AttendancePunch;
use App\Models\Employee;
use App\Models\MobileToken;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Navigation;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Modul per paket: Absensi & Karyawan hanya terbuka bila paket langganan
 * klien menyertakannya (atau admin platform membukanya manual). Tertutup
 * berarti menu, halaman, API HP, dan mesin absen ditolak untuk klien itu
 * saja, dan datanya tetap ada.
 */
class PlanModulesTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->platformAdmin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->platformAdmin->forceFill(['is_platform_admin' => true])->save();
    }

    /** @return array{tenant: Tenant, admin: User} */
    private function client(string $slug): array
    {
        return app(TenantProvisioner::class)->create('Klien '.$slug, $slug, 'Admin '.$slug, $slug.'@contoh.test', 'rahasia123');
    }

    private function attendancePlan(): Plan
    {
        return $this->plan(['modules' => [ModuleAccess::ATTENDANCE]]);
    }

    /** Karyawan bermetode HP+mesin yang terhubung ke akun, plus mesin absen. */
    private function attendanceData(Tenant $tenant, User $user, string $serial): Employee
    {
        return $this->as($tenant, function () use ($user, $serial) {
            AttendanceDevice::create(['name' => 'Pintu', 'serial_number' => $serial, 'is_active' => true]);

            return Employee::create([
                'code' => Employee::nextCode(),
                'name' => 'Karyawan '.$serial,
                'user_id' => $user->id,
                'attendance_method' => Employee::METHOD_BOTH,
                'machine_pin' => '101',
                'joined_at' => '2026-01-01',
                'is_active' => true,
            ]);
        });
    }

    private function navLabels(User $user): array
    {
        $this->actingAs($user)->get(route('admin.billing.index'))->assertOk();

        return collect(Navigation::sections())->pluck('label')->filter()->values()->all();
    }

    private function assertClosed(Tenant $tenant, User $admin, Employee $employee, string $serial): void
    {
        $this->assertFalse(app(ModuleAccess::class)->enabled($tenant->id, ModuleAccess::ATTENDANCE));

        // Web: semua halaman modul ditolak, juga untuk Super Admin klien.
        foreach (['admin.attendance.index', 'admin.attendance.report', 'admin.attendance-leaves.index', 'admin.employees.index',
            'admin.job-positions.index', 'admin.work-shifts.index', 'admin.attendance-settings.index'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertForbidden();
        }
        $this->actingAs($admin)->get(route('admin.employees.edit', $employee))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.employees.store'), ['name' => 'Baru'])->assertForbidden();
        $this->assertFalse($admin->fresh()->can('employees.view'));

        // Menu Absensi hilang.
        $this->assertNotContains('Absensi', $this->navLabels($admin));

        // Tampilan baru (Next.js): halaman modul ditolak lewat jembatan JSON,
        // izin modul tidak dikirim, dan sesi menandai modul tertutup.
        $next = ['X-Paketpas-Client' => 'next', 'Accept' => 'application/json'];
        $this->actingAs($admin)->withHeaders($next)->get(route('admin.attendance.index'))->assertForbidden();
        $this->actingAs($admin)->withHeaders($next)->get(route('admin.employees.index'))->assertForbidden();
        $session = $this->actingAs($admin)->withHeaders($next)->get(route('admin.frontend.session'))->assertOk();
        $this->assertNotContains('employees.view', $session->json('permissions'));
        $this->assertNotContains('attendance.view', $session->json('permissions'));
        $this->assertSame([false], array_column($session->json('modules'), 'enabled'));
        $this->assertNotContains('Absensi', array_column($session->json('navigation'), 'label'));

        // API HP: absen ditolak dengan JSON yang jelas, menu absen di HP mati.
        $token = MobileToken::issue($admin, 'HP')[1];
        $this->withToken($token)->getJson('/api/mobile/absen')
            ->assertForbidden()->assertJsonPath('module_disabled', ModuleAccess::ATTENDANCE);
        $this->withToken($token)->postJson('/api/mobile/absen', ['type' => 'in'])->assertForbidden();
        $this->withToken($token)->getJson('/api/mobile/absen/riwayat')->assertForbidden();
        $this->withToken($token)->getJson('/api/mobile/me')->assertOk()->assertJsonPath('user.can.absen', false);

        // Mesin absen: diperlakukan seperti mesin tak dikenal, tap tidak disimpan.
        $before = $this->as($tenant, fn () => AttendancePunch::count());
        $this->get('/iclock/cdata?SN='.$serial)->assertStatus(401);
        $this->call('POST', '/iclock/cdata?SN='.$serial.'&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            "101\t2026-12-15 07:50:00\t0\t1\t0\t0\n")->assertStatus(401);
        $this->assertSame($before, $this->as($tenant, fn () => AttendancePunch::count()));

        // Data tidak dihapus.
        $this->assertTrue($this->as($tenant, fn () => Employee::whereKey($employee->id)->exists()));
        $this->assertSame(1, $this->as($tenant, fn () => AttendanceDevice::count()));
    }

    private function assertOpen(Tenant $tenant, User $admin, string $serial): void
    {
        $this->assertTrue(app(ModuleAccess::class)->enabled($tenant->id, ModuleAccess::ATTENDANCE));
        $this->actingAs($admin)->get(route('admin.attendance.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.employees.index'))->assertOk();
        $this->assertContains('Absensi', $this->navLabels($admin));

        $session = $this->actingAs($admin)->withHeaders(['X-Paketpas-Client' => 'next', 'Accept' => 'application/json'])
            ->get(route('admin.frontend.session'))->assertOk();
        $this->assertSame([['code' => ModuleAccess::ATTENDANCE, 'enabled' => true]],
            array_map(fn (array $m) => ['code' => $m['code'], 'enabled' => $m['enabled']], $session->json('modules')));
        $this->assertContains('employees.view', $session->json('permissions'));

        $token = MobileToken::issue($admin, 'HP')[1];
        $this->withToken($token)->getJson('/api/mobile/me')->assertOk()->assertJsonPath('user.can.absen', true);
        $this->withToken($token)->getJson('/api/mobile/absen')->assertOk();

        $this->get('/iclock/cdata?SN='.$serial)->assertOk();
    }

    public function test_tenant_without_subscription_keeps_full_access(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->client('tanpa-paket');
        $this->attendanceData($tenant, $admin, 'SN-NOSUB');

        $this->assertOpen($tenant, $admin, 'SN-NOSUB');
    }

    public function test_plan_without_module_closes_attendance_everywhere_without_deleting_data(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->client('dasar');
        $employee = $this->attendanceData($tenant, $admin, 'SN-DASAR');
        $this->subscribe($tenant, $this->plan());

        $this->assertClosed($tenant, $admin, $employee, 'SN-DASAR');

        // Pindah ke paket yang menyertakan modul: semuanya kembali, data utuh.
        $this->manager()->changePlan($this->sub($tenant), $this->attendancePlan(), Subscription::CYCLE_MONTHLY);
        $this->assertOpen($tenant, $admin, 'SN-DASAR');
        $this->assertSame('Karyawan SN-DASAR', $this->as($tenant, fn () => Employee::findOrFail($employee->id)->name));
    }

    public function test_attendance_machine_of_closed_tenant_is_refused_without_any_login(): void
    {
        ['tenant' => $closed, 'admin' => $closedAdmin] = $this->client('mesin-tutup');
        ['tenant' => $open, 'admin' => $openAdmin] = $this->client('mesin-buka');
        $this->attendanceData($closed, $closedAdmin, 'SN-M-TUTUP');
        $this->attendanceData($open, $openAdmin, 'SN-M-BUKA');
        $this->subscribe($closed, $this->plan());
        $this->subscribe($open, $this->attendancePlan());

        $attlog = "101\t2026-12-15 07:50:00\t0\t1\t0\t0\n";

        $this->get('/iclock/cdata?SN=SN-M-TUTUP')->assertStatus(401);
        $this->call('POST', '/iclock/cdata?SN=SN-M-TUTUP&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $attlog)
            ->assertStatus(401);
        $this->assertSame(0, $this->as($closed, fn () => AttendancePunch::count()));

        $this->call('POST', '/iclock/cdata?SN=SN-M-BUKA&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $attlog)
            ->assertOk()->assertSee('OK: 1');
        $this->assertSame(1, $this->as($open, fn () => AttendancePunch::count()));
    }

    public function test_modules_are_isolated_per_tenant(): void
    {
        ['tenant' => $closed, 'admin' => $closedAdmin] = $this->client('tutup');
        ['tenant' => $open, 'admin' => $openAdmin] = $this->client('buka');
        $closedEmployee = $this->attendanceData($closed, $closedAdmin, 'SN-TUTUP');
        $this->attendanceData($open, $openAdmin, 'SN-BUKA');

        $this->subscribe($closed, $this->plan());
        $this->subscribe($open, $this->attendancePlan());

        $this->assertClosed($closed, $closedAdmin, $closedEmployee, 'SN-TUTUP');
        $this->assertOpen($open, $openAdmin, 'SN-BUKA');

        // Tenant 1 (data lama) tetap terbuka.
        $this->assertTrue(app(ModuleAccess::class)->enabled(1, ModuleAccess::ATTENDANCE));
        $this->actingAs($this->platformAdmin)->get(route('admin.attendance.index'))->assertOk();
    }

    public function test_platform_override_beats_the_plan_and_unknown_tenant_is_closed(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->client('override');
        $employee = $this->attendanceData($tenant, $admin, 'SN-OVR');
        $this->subscribe($tenant, $this->plan());

        $update = fn (string $mode) => $this->actingAs($this->platformAdmin)
            ->put(route('admin.platform.tenants.update', $tenant), [
                'name' => $tenant->name, 'is_active' => 1, 'modules' => [ModuleAccess::ATTENDANCE => $mode],
            ])->assertSessionHasNoErrors();

        $update(ModuleAccess::OVERRIDE_ON);
        $this->assertOpen($tenant, $admin, 'SN-OVR');

        // "Selalu mati" menang walau paketnya menyertakan modul.
        $update(ModuleAccess::OVERRIDE_OFF);
        $this->manager()->changePlan($this->sub($tenant), $this->attendancePlan(), Subscription::CYCLE_MONTHLY);
        $this->assertClosed($tenant, $admin, $employee, 'SN-OVR');

        $update(ModuleAccess::OVERRIDE_PLAN);
        $this->assertNull($tenant->fresh()->module_overrides);
        $this->assertOpen($tenant, $admin, 'SN-OVR');

        // Simpan nama saja tidak mengubah setelan modul.
        $update(ModuleAccess::OVERRIDE_OFF);
        $this->actingAs($this->platformAdmin)->put(route('admin.platform.tenants.update', $tenant), ['name' => 'Ganti', 'is_active' => 1]);
        $this->assertSame([ModuleAccess::ATTENDANCE => false], $tenant->fresh()->moduleOverrides());

        // Gagal-tertutup.
        $modules = app(ModuleAccess::class);
        $this->assertFalse($modules->enabled(null, ModuleAccess::ATTENDANCE));
        $this->assertFalse($modules->enabled(9999, ModuleAccess::ATTENDANCE));
        $this->assertFalse($modules->enabled(1, 'modul-tak-dikenal'));
    }

    public function test_client_admin_cannot_change_modules_or_plans(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->client('nakal');
        $plan = $this->plan();
        $this->subscribe($tenant, $plan);

        $this->actingAs($admin)->put(route('admin.platform.tenants.update', $tenant), [
            'name' => $tenant->name, 'is_active' => 1, 'modules' => [ModuleAccess::ATTENDANCE => ModuleAccess::OVERRIDE_ON],
        ])->assertForbidden();
        $this->actingAs($admin)->put(route('admin.platform.plans.update', $plan), [
            'name' => $plan->name, 'price_monthly' => 0, 'price_yearly' => 0, 'modules' => [ModuleAccess::ATTENDANCE],
        ])->assertForbidden();

        $this->assertSame([], $tenant->fresh()->moduleOverrides());
        $this->assertFalse($plan->fresh()->includesModule(ModuleAccess::ATTENDANCE));
        $this->assertFalse(app(ModuleAccess::class)->enabled($tenant->id, ModuleAccess::ATTENDANCE));
    }

    public function test_platform_admin_sets_plan_modules(): void
    {
        $plan = $this->plan();
        $payload = ['name' => $plan->name, 'price_monthly' => 100000, 'price_yearly' => 1000000, 'is_active' => 1];

        $this->actingAs($this->platformAdmin)
            ->put(route('admin.platform.plans.update', $plan), $payload + ['modules' => [ModuleAccess::ATTENDANCE]])
            ->assertSessionHasNoErrors();
        $this->assertSame([ModuleAccess::ATTENDANCE], $plan->fresh()->moduleCodes());

        $this->actingAs($this->platformAdmin)->get(route('admin.platform.plans.index'))
            ->assertOk()->assertSee('Termasuk Absensi &amp; Karyawan', false);

        // Tanpa centang: modul dilepas.
        $this->actingAs($this->platformAdmin)->put(route('admin.platform.plans.update', $plan), $payload)->assertSessionHasNoErrors();
        $this->assertSame([], $plan->fresh()->moduleCodes());

        // Kode modul tak dikenal ditolak.
        $this->actingAs($this->platformAdmin)
            ->put(route('admin.platform.plans.update', $plan), $payload + ['modules' => ['payroll']])
            ->assertSessionHasErrors('modules.0');

        // Paket baru dengan modul.
        $this->actingAs($this->platformAdmin)->post(route('admin.platform.plans.store'), [
            'name' => 'Lengkap', 'price_monthly' => 0, 'price_yearly' => 0, 'modules' => [ModuleAccess::ATTENDANCE],
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Plan::where('code', 'lengkap')->firstOrFail()->includesModule(ModuleAccess::ATTENDANCE));
    }

    public function test_pages_show_module_state(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->client('halaman');
        $this->subscribe($tenant, $this->plan());

        $this->actingAs($admin)->get(route('admin.billing.index'))->assertOk()
            ->assertSee('data-billing-module="attendance" data-enabled="no"', false);

        $this->actingAs($this->platformAdmin)->get(route('admin.platform.tenants.index'))->assertOk()
            ->assertSee('data-tenant-module="attendance" data-enabled="no"', false)
            ->assertSee('data-tenant-module="attendance" data-enabled="yes"', false);
    }

    public function test_user_form_does_not_touch_employee_link_when_module_is_closed(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->client('pengguna');
        $staff = $this->as($tenant, fn () => User::create([
            'name' => 'Staf', 'email' => 'staf@contoh.test', 'password' => 'rahasia123',
            'role_id' => $admin->role_id, 'is_active' => true,
        ]));
        $employee = $this->attendanceData($tenant, $staff, 'SN-USER');
        $this->subscribe($tenant, $this->plan());

        $this->actingAs($admin)->get(route('admin.users.edit', $staff))->assertOk()->assertDontSee('name="employee_id"', false);

        $this->actingAs($admin)->put(route('admin.users.update', $staff), [
            'name' => 'Staf', 'email' => 'staf@contoh.test', 'role_id' => $admin->role_id, 'is_active' => 1, 'employee_id' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame($staff->id, $this->as($tenant, fn () => Employee::findOrFail($employee->id)->user_id));
    }

    public function test_migration_keeps_tenant_one_open(): void
    {
        $this->assertSame([ModuleAccess::ATTENDANCE => true], Tenant::findOrFail(1)->moduleOverrides());

        // Walau tenant 1 diberi paket tanpa modul, absensinya tetap jalan.
        $this->subscribe(Tenant::findOrFail(1), $this->plan());
        $this->actingAs($this->platformAdmin)->get(route('admin.attendance.index'))->assertOk();
    }
}
