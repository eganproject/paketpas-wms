<?php

namespace Tests\Feature\Frontend;

use App\Models\AttendanceDevice;
use App\Models\AttendanceLeave;
use App\Models\AttendanceLocation;
use App\Models\AttendancePunch;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\JobPosition;
use App\Models\MobileToken;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockApiAllowedIp;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\InteractsWithBilling;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Absensi, Karyawan, Jabatan, Shift & Libur,
 * Pengguna, Peran, Hak Akses, Profil, Langganan, Akses API Stok, Aplikasi
 * Android, dan halaman admin platform di tampilan Next.js.
 *
 * Selain bentuk data: sandi, remember token, token HP, dan hash token API
 * stok tidak pernah ikut JSON; kemampuan platform terpisah dari izin
 * tenant; data klien lain tidak pernah terlihat.
 */
class PeopleSettingsPlatformPagesTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    private const REMEMBER = 'remember-token-sangat-rahasia';

    private const MOBILE_TOKEN = 'mobile-token-sangat-rahasia-123';

    private User $admin;

    private User $nobody;

    private Employee $budi;

    private Employee $siti;

    private AttendancePunch $selfiePunch;

    private AttendanceLeave $leave;

    private WorkShift $shift;

    private JobPosition $position;

    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Jakarta'));

        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->admin->forceFill(['remember_token' => self::REMEMBER, 'phone' => '0811111111'])->save();

        $empty = Role::create(['name' => 'Tamu', 'slug' => 'tamu', 'is_super_admin' => false]);
        $this->nobody = User::factory()->create(['role_id' => $empty->id]);

        MobileToken::create(['user_id' => $this->admin->id, 'name' => 'HP Gudang', 'token' => hash('sha256', self::MOBILE_TOKEN)]);

        $this->inA(function () {
            $this->shift = WorkShift::create([
                'name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '17:00', 'break_start' => '12:00', 'break_end' => '13:00',
                'work_days' => [1, 2, 3, 4, 5, 6], 'late_tolerance_minutes' => 10, 'is_active' => true,
            ]);
            WorkShift::create(['name' => 'Malam', 'start_time' => '20:00', 'end_time' => '05:00', 'work_days' => [1, 3, 5], 'late_tolerance_minutes' => 5, 'is_active' => true]);
            $role = Role::where('slug', 'staff-gudang')->firstOrFail();
            $this->position = JobPosition::create(['name' => 'Staf Gudang', 'role_id' => $role->id, 'is_active' => true]);

            $device = AttendanceDevice::create(['name' => 'Mesin Pintu', 'serial_number' => 'SN-1', 'is_active' => true, 'last_seen_at' => now()]);
            AttendanceLocation::create(['name' => 'Gudang Utama', 'latitude' => -6.2, 'longitude' => 106.8, 'radius_meters' => 150, 'is_active' => true]);

            $this->budi = Employee::create([
                'code' => Employee::nextCode(), 'name' => 'Budi Santoso', 'job_position_id' => $this->position->id, 'work_shift_id' => $this->shift->id,
                'attendance_method' => 'machine', 'machine_pin' => '101', 'joined_at' => '2026-10-01', 'is_active' => true,
            ]);
            $this->siti = Employee::create([
                'code' => Employee::nextCode(), 'name' => 'Siti Aminah', 'job_position_id' => $this->position->id, 'work_shift_id' => $this->shift->id,
                'attendance_method' => 'phone', 'joined_at' => '2026-10-01', 'is_active' => true,
            ]);

            AttendancePunch::create(['employee_id' => $this->budi->id, 'source' => 'machine', 'punched_at' => now()->setTime(7, 55), 'attendance_device_id' => $device->id, 'machine_pin' => '101']);
            $this->selfiePunch = AttendancePunch::create([
                'employee_id' => $this->siti->id, 'source' => 'phone', 'punched_at' => now()->setTime(8, 20),
                'latitude' => -6.2, 'longitude' => 106.8, 'selfie_path' => 'attendance/selfies/siti.jpg',
            ]);
            AttendancePunch::create(['employee_id' => null, 'source' => 'machine', 'punched_at' => now()->setTime(8, 1), 'attendance_device_id' => $device->id, 'machine_pin' => '999']);

            $this->leave = AttendanceLeave::create(['employee_id' => $this->siti->id, 'type' => 'sakit', 'start_date' => '2026-12-10', 'end_date' => '2026-12-11', 'reason' => 'Demam']);
            Holiday::create(['date' => '2026-12-25', 'name' => 'Hari Raya Natal']);
            StockApiAllowedIp::create(['ip_address' => '10.0.0.5', 'label' => 'Server ERP', 'is_active' => true]);
        });

        $this->tenantB = $this->makeTenant('klien-b');
        $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'pemilik-b', 'is_super_admin' => true]);
            User::factory()->create(['name' => 'Pengguna Beta', 'email' => 'beta@klien-b.test', 'role_id' => $role->id]);
            Employee::create(['code' => Employee::nextCode(), 'name' => 'Karyawan Beta', 'attendance_method' => 'phone', 'is_active' => true]);
            JobPosition::create(['name' => 'Jabatan Beta', 'is_active' => true]);
            WorkShift::create(['name' => 'Shift Beta', 'start_time' => '09:00', 'end_time' => '18:00', 'work_days' => [1], 'is_active' => true]);
            StockApiAllowedIp::create(['ip_address' => '10.9.9.9', 'label' => 'IP Beta', 'is_active' => true]);
        });
    }

    private function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    private function send(string $method, string $uri, array $data = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->json($method, $uri, $data, ['X-Paketpas-Client' => 'next']);
    }

    private function inA(callable $callback): mixed
    {
        return $this->as(1, $callback);
    }

    private function platformAdmin(): User
    {
        $this->admin->forceFill(['is_platform_admin' => true])->save();

        return $this->admin->refresh();
    }

    private function assertNoSecrets(TestResponse $response): void
    {
        $content = $response->getContent();
        $this->assertStringNotContainsString('"password"', $content);
        $this->assertStringNotContainsString('remember_token', $content);
        $this->assertStringNotContainsString(self::REMEMBER, $content);
        $this->assertStringNotContainsString(self::MOBILE_TOKEN, $content);
        $this->assertStringNotContainsString(hash('sha256', self::MOBILE_TOKEN), $content);
        $this->assertStringNotContainsString('stock_api_token_hash', $content);
        $this->assertStringNotContainsString('$2y$', $content);
    }

    public function test_attendance_pages_send_days_stats_and_punch_labels(): void
    {
        $index = $this->next('/admin/attendance?date=2026-12-15')->assertOk()
            ->assertJsonPath('view', 'admin.attendance.index')
            ->assertJsonStructure(['data' => ['date', 'days', 'stats', 'statusFilters', 'hasEmployees'], 'flash']);
        $names = collect($index->json('data.days.data'))->pluck('employee.name')->all();
        $this->assertContains('Budi Santoso', $names);
        $this->assertNotContains('Karyawan Beta', $names);
        $budi = collect($index->json('data.days.data'))->firstWhere('employee.name', 'Budi Santoso');
        $this->assertSame('Mesin', $budi['checkIn']['source_label'] ?? null);
        $siti = collect($index->json('data.days.data'))->firstWhere('employee.name', 'Siti Aminah');
        $this->assertTrue($siti['checkIn']['has_selfie']);
        $this->assertSame('HP', $siti['checkIn']['source_label']);
        $this->assertSame('HP', $siti['employee']['method_label']);

        $this->next("/admin/attendance/employees/{$this->budi->id}?month=2026-12")->assertOk()
            ->assertJsonPath('view', 'admin.attendance.employee')
            ->assertJsonPath('data.employee.name', 'Budi Santoso')
            ->assertJsonPath('data.employee.initials', 'BS')
            ->assertJsonStructure(['data' => ['month', 'days', 'summary', 'punches']]);

        $this->next('/admin/attendance/report?month=2026-12')->assertOk()
            ->assertJsonPath('view', 'admin.attendance.report')
            ->assertJsonStructure(['data' => ['month', 'rows']]);

        $this->next('/admin/attendance', $this->nobody)->assertForbidden();
        $this->next("/admin/attendance/employees/{$this->budi->id}", $this->nobody)->assertForbidden();
    }

    public function test_leave_pages_send_labels_and_form_data(): void
    {
        $this->next('/admin/attendance-leaves?month=2026-12')->assertOk()
            ->assertJsonPath('view', 'admin.attendance-leaves.index')
            ->assertJsonPath('data.leaves.data.0.type_label', 'Sakit')
            ->assertJsonPath('data.leaves.data.0.days', 2)
            ->assertJsonPath('data.leaves.data.0.has_attachment', false)
            ->assertJsonStructure(['data' => ['leaves' => ['data', 'meta'], 'month', 'counts', 'awayToday']]);

        $this->next('/admin/attendance-leaves/create')->assertOk()->assertJsonPath('view', 'admin.attendance-leaves.form')
            ->assertJsonStructure(['data' => ['employees', 'selectedDate']]);
        $this->next("/admin/attendance-leaves/{$this->leave->id}/edit")->assertOk()->assertJsonPath('data.leave.id', $this->leave->id);

        $this->send('POST', '/admin/attendance-leaves', [])->assertStatus(422)->assertJsonValidationErrors(['employee_id']);
        $this->next('/admin/attendance-leaves', $this->nobody)->assertForbidden();
    }

    public function test_attendance_settings_send_devices_locations_and_unmatched_pins(): void
    {
        $response = $this->next('/admin/attendance-settings')->assertOk()
            ->assertJsonPath('view', 'admin.attendance-settings.index')
            ->assertJsonPath('data.devices.0.is_online', true)
            ->assertJsonPath('data.locations.0.name', 'Gudang Utama')
            ->assertJsonStructure(['data' => ['unmatchedPins', 'requireSelfie', 'allowOutside', 'defaultMethod', 'serverHost', 'serverPort', 'serverSecure']]);
        $this->assertContains('999', collect($response->json('data.unmatchedPins'))->pluck('machine_pin')->all());

        $this->next('/admin/attendance-settings', $this->nobody)->assertForbidden();
    }

    public function test_employee_position_and_shift_pages_are_tenant_scoped(): void
    {
        $employees = $this->next('/admin/employees')->assertOk()
            ->assertJsonPath('view', 'admin.employees.index')
            ->assertJsonStructure(['data' => ['employees' => ['data', 'meta'], 'positions']]);
        $rows = collect($employees->json('data.employees.data'));
        $this->assertSame(['Budi Santoso', 'Siti Aminah'], $rows->pluck('name')->sort()->values()->all());
        $this->assertSame('Mesin', $rows->firstWhere('name', 'Budi Santoso')['method_label']);
        $this->assertStringNotContainsString('Beta', $employees->getContent());
        $this->assertNoSecrets($employees);

        $create = $this->next('/admin/employees/create')->assertOk()->assertJsonPath('view', 'admin.employees.create')
            ->assertJsonStructure(['data' => ['positions', 'code', 'users', 'shifts', 'defaultMethod']]);
        $this->assertNoSecrets($create);
        $this->next("/admin/employees/{$this->budi->id}/edit")->assertOk()->assertJsonPath('data.employee.machine_pin', '101');

        $this->next('/admin/job-positions')->assertOk()->assertJsonPath('view', 'admin.job-positions.index')
            ->assertJsonPath('data.positions.data.0.name', 'Staf Gudang')
            ->assertJsonPath('data.positions.data.0.employees_count', 2)
            ->assertJsonMissingPath('data.positions.data.1');
        $this->next('/admin/job-positions/create')->assertOk()->assertJsonStructure(['data' => ['roles']]);
        $this->next("/admin/job-positions/{$this->position->id}/edit")->assertOk()->assertJsonPath('data.position.id', $this->position->id);

        $shifts = $this->next('/admin/work-shifts?year=2026')->assertOk()->assertJsonPath('view', 'admin.work-shifts.index');
        $pagi = collect($shifts->json('data.shifts.data') ?? $shifts->json('data.shifts'))->firstWhere('name', 'Pagi');
        $this->assertSame('08:00–17:00', $pagi['time_range']);
        $this->assertFalse($pagi['is_overnight']);
        $malam = collect($shifts->json('data.shifts.data') ?? $shifts->json('data.shifts'))->firstWhere('name', 'Malam');
        $this->assertTrue($malam['is_overnight']);
        $this->assertStringContainsString('Hari Raya Natal', $shifts->getContent());
        $this->assertStringNotContainsString('Shift Beta', $shifts->getContent());
        $this->next("/admin/work-shifts/{$this->shift->id}/edit")->assertOk()->assertJsonPath('data.shift.name', 'Pagi');

        $this->send('POST', '/admin/employees', [])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->send('POST', '/admin/work-shifts', [])->assertStatus(422)->assertJsonValidationErrors(['name']);

        foreach (['/admin/employees', '/admin/job-positions', '/admin/work-shifts'] as $uri) {
            $this->next($uri, $this->nobody)->assertForbidden();
        }
    }

    public function test_user_pages_never_send_password_or_tokens(): void
    {
        foreach (['/admin/users', '/admin/users/create', "/admin/users/{$this->admin->id}", "/admin/users/{$this->admin->id}/edit", '/profile'] as $uri) {
            $response = $this->next($uri)->assertOk();
            $this->assertNoSecrets($response);
        }

        $index = $this->next('/admin/users')->assertJsonPath('view', 'admin.users.index');
        $this->assertStringNotContainsString('Pengguna Beta', $index->getContent());
        $this->assertNotNull(collect($index->json('data.users.data'))->firstWhere('email', 'admin@paketpas.test')['initials']);

        $this->next("/admin/users/{$this->admin->id}/edit")->assertJsonStructure(['data' => ['user', 'roles', 'employees']]);
        $this->next('/profile')->assertJsonPath('view', 'profile.edit')->assertJsonPath('data.user.email', 'admin@paketpas.test');

        $beta = User::withoutGlobalScopes()->where('email', 'beta@klien-b.test')->firstOrFail();
        $this->next("/admin/users/{$beta->id}")->assertNotFound();

        $this->send('POST', '/admin/users', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'email', 'password', 'role_id']);
        $this->next('/admin/users', $this->nobody)->assertForbidden();
    }

    public function test_password_and_profile_errors_keep_their_field_names(): void
    {
        $this->send('PUT', '/password', ['current_password' => 'salah', 'password' => 'a', 'password_confirmation' => 'b'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password', 'password']);

        $this->send('PATCH', '/profile', ['name' => '', 'email' => 'bukan-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email']);

        $this->send('PATCH', '/profile', ['name' => 'Admin Baru', 'email' => 'admin@paketpas.test', 'phone' => '0822'])
            ->assertOk()
            ->assertJsonPath('redirect', '/profile')
            ->assertJsonPath('flash.status', 'profile-updated');

        $this->send('PUT', '/password', ['current_password' => 'password', 'password' => 'SandiBaru123!', 'password_confirmation' => 'SandiBaru123!'])
            ->assertOk()
            ->assertJsonPath('flash.status', 'password-updated');
        $this->assertTrue(Hash::check('SandiBaru123!', $this->admin->refresh()->password));
    }

    public function test_role_and_permission_pages(): void
    {
        $this->next('/admin/roles?per_page=24')->assertOk()
            ->assertJsonPath('view', 'admin.roles.index')
            ->assertJsonPath('data.roles.meta.per_page', 24)
            ->assertJsonStructure(['data' => ['roles' => ['data' => [['id', 'name', 'slug', 'is_super_admin', 'users_count', 'permissions_count']]]]]);

        $create = $this->next('/admin/roles/create')->assertOk()->assertJsonPath('data.assigned', []);
        $this->assertIsArray($create->json('data.permissionGroups'));
        $this->assertArrayHasKey('Pengguna', $create->json('data.permissionGroups'));

        $staff = Role::where('slug', 'staff-gudang')->firstOrFail();
        $this->next("/admin/roles/{$staff->id}/edit")->assertOk()
            ->assertJsonPath('data.role.slug', 'staff-gudang')
            ->assertJsonPath('data.usersCount', $staff->users()->count());
        // Blade tetap menghitung sendiri.
        $this->actingAs($this->admin)->get("/admin/roles/{$staff->id}/edit")->assertOk()->assertViewMissing('usersCount');

        $this->send('POST', '/admin/roles', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $permissions = $this->next("/admin/permissions?role={$staff->id}")->assertOk()
            ->assertJsonPath('view', 'admin.permissions.index')
            ->assertJsonPath('data.role.id', $staff->id)
            ->assertJsonPath('data.grantable', null)
            ->assertJsonStructure(['data' => ['roles' => [['id', 'users_count', 'permissions', 'job_positions']]]]);
        $this->assertSame('Staf Gudang', collect($permissions->json('data.roles'))->firstWhere('id', $staff->id)['job_positions'][0]['name']);

        $ids = Permission::whereIn('slug', ['products.view'])->pluck('id')->all();
        $this->send('PUT', '/admin/permissions', ['role_id' => $staff->id, 'permissions' => $ids])->assertOk()
            ->assertJsonPath('redirect', "/admin/permissions?role={$staff->id}")
            ->assertJsonPath('flash.success', 'Hak akses Staff Gudang berhasil disimpan.');

        foreach (['/admin/roles', '/admin/permissions'] as $uri) {
            $this->next($uri, $this->nobody)->assertForbidden();
        }
    }

    public function test_stock_api_access_is_tenant_scoped(): void
    {
        $response = $this->next('/admin/stock-api-access')->assertOk()
            ->assertJsonPath('view', 'admin.stock-api-access.index')
            ->assertJsonPath('data.ips.data.0.ip_address', '10.0.0.5')
            ->assertJsonMissingPath('data.ips.data.1');
        $this->assertStringNotContainsString('10.9.9.9', $response->getContent());

        $this->send('POST', '/admin/stock-api-access', ['ip_address' => 'bukan-ip'])->assertStatus(422)->assertJsonValidationErrors(['ip_address']);
        $this->next('/admin/stock-api-access', $this->nobody)->assertForbidden();
    }

    public function test_tenant_billing_page_sends_subscription_labels_and_own_invoices(): void
    {
        $plan = $this->plan(['name' => 'Bisnis', 'max_skus' => 100]);
        $tenantA = Tenant::findOrFail(1);
        $this->subscribe($tenantA, $plan, 'yearly');
        $this->subscribe($this->tenantB, $plan);
        $this->travel(15)->days();
        $this->advance($tenantA);
        $this->advance($this->tenantB);

        $response = $this->next('/admin/billing')->assertOk()
            ->assertJsonPath('view', 'admin.billing.index')
            ->assertJsonPath('data.plan.name', 'Bisnis')
            ->assertJsonPath('data.subscription.cycle_label', 'Tahunan')
            ->assertJsonPath('data.invoices.0.status_label', 'Belum dibayar')
            ->assertJsonPath('data.invoices.0.is_open', true)
            ->assertJsonMissingPath('data.invoices.1')
            ->assertJsonStructure(['data' => ['subscription' => ['status', 'status_label', 'is_read_only', 'paid_through'], 'usage' => [['metric', 'label', 'used', 'limit', 'level', 'hard']], 'openInvoice', 'instructions' => ['lines', 'ready'], 'gatewayFields', 'events']]);
        $this->assertNoSecrets($response);

        // Galat referensi transfer tetap per kolom.
        $invoice = $response->json('data.openInvoice.id');
        $this->send('POST', "/admin/billing/invoices/{$invoice}/pay", [])->assertStatus(422)->assertJsonValidationErrors(['reference']);

        $this->next('/admin/billing', $this->nobody)->assertForbidden();
    }

    public function test_platform_pages_need_platform_admin_not_tenant_super_admin(): void
    {
        foreach (['/admin/platform/tenants', '/admin/platform/billing', '/admin/platform/plans', '/admin/mobile-app'] as $uri) {
            // Super Admin tenant pun ditolak: ini kemampuan platform.
            $this->next($uri)->assertForbidden();
        }

        $platform = $this->platformAdmin();
        $this->next('/admin/platform/plans', $platform)->assertOk()->assertJsonPath('view', 'admin.platform.plans.index');
        $this->next('/admin/mobile-app', $platform)->assertOk()
            ->assertJsonPath('view', 'admin.mobile-app.index')
            ->assertJsonStructure(['data' => ['releases' => ['data', 'meta'], 'latest', 'requiredCode', 'downloadUrl', 'pageUrl', 'maxUploadMb', 'pageQrSvg']]);
        $this->actingAs($platform)->get('/admin/mobile-app')->assertOk()->assertViewMissing('pageQrSvg');
    }

    public function test_platform_tenants_never_send_token_hash_and_rotation_shows_token_once(): void
    {
        $platform = $this->platformAdmin();
        $this->tenantB->forceFill(['stock_api_token_hash' => hash('sha256', 'token-lama-beta')])->save();

        $index = $this->next('/admin/platform/tenants', $platform)->assertOk()->assertJsonPath('view', 'admin.platform.tenants.index');
        $beta = collect($index->json('data.tenants'))->firstWhere('slug', 'klien-b');
        $this->assertTrue($beta['stock_api_token_exists']);
        $this->assertStringNotContainsString(hash('sha256', 'token-lama-beta'), $index->getContent());
        $this->assertNoSecrets($index);

        $rotated = $this->send('POST', "/admin/platform/tenants/{$this->tenantB->id}/stock-api-token", [], $platform)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('new_stock_api_key.tenant', 'Klien klien-b')
            ->assertJsonPath('flash.success', 'Token API stok baru untuk Klien klien-b dibuat. Token lama tidak berlaku lagi.');
        $token = $rotated->json('new_stock_api_key.value');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);

        // Halaman berikutnya tidak lagi berisi token itu.
        $after = $this->next('/admin/platform/tenants', $platform)->assertOk();
        $this->assertStringNotContainsString($token, $after->getContent());
        $this->assertNotSame(hash('sha256', 'token-lama-beta'), $this->tenantB->refresh()->stock_api_token_hash);

        // Blade tetap memakai flash sekali tampil.
        $this->actingAs($platform)->post("/admin/platform/tenants/{$this->tenantB->id}/stock-api-token")
            ->assertRedirect()->assertSessionHas('stock_api_token');

        $this->send('POST', '/admin/platform/tenants', [], $platform)->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'admin_name', 'admin_email', 'admin_password']);
    }

    public function test_platform_billing_sends_keyed_subscriptions_and_scheduler_flag(): void
    {
        $platform = $this->platformAdmin();
        $plan = $this->plan(['name' => 'Bisnis']);
        $this->subscribe($this->tenantB, $plan);
        $this->travel(15)->days();
        $this->advance($this->tenantB);

        $response = $this->next('/admin/platform/billing', $platform)->assertOk()
            ->assertJsonPath('view', 'admin.platform.billing.index')
            ->assertJsonPath('data.schedulerEnabled', (bool) config('billing.scheduler_enabled'))
            ->assertJsonPath("data.subscriptions.{$this->tenantB->id}.plan.name", 'Bisnis')
            ->assertJsonPath("data.tenantNames.{$this->tenantB->id}", 'Klien klien-b')
            ->assertJsonPath('data.openInvoices.0.tenant_id', $this->tenantB->id)
            ->assertJsonStructure(['data' => ['tenants', 'warnings', 'pending', 'plans']]);
        $this->assertNoSecrets($response);
        $this->actingAs($platform)->get('/admin/platform/billing')->assertOk()->assertViewMissing('schedulerEnabled');

        $invoice = $response->json('data.openInvoices.0.id');
        $this->send('POST', "/admin/platform/billing/invoices/{$invoice}/record", [], $platform)->assertStatus(422)->assertJsonValidationErrors(['reference']);
        $this->send('POST', "/admin/platform/billing/{$this->tenantB->id}/cancel", ['mode' => 'now'], $platform)->assertStatus(422)->assertJsonValidationErrors(['confirm']);

        $this->next('/admin/platform/plans', $platform)->assertOk()
            ->assertJsonStructure(['data' => ['plans' => [['id', 'code', 'name', 'price_monthly', 'price_yearly', 'is_active', 'subscriptions_count']]]]);
    }
}
