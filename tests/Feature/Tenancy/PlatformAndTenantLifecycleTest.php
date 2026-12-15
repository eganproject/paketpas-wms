<?php

namespace Tests\Feature\Tenancy;

use App\Models\AttendanceDevice;
use App\Models\MobileAppRelease;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockApiAllowedIp;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Celah yang ditutup sebelum klien kedua masuk:
 * admin platform terpisah, pembuatan tenant, tenant nonaktif, dan folder
 * unggahan per tenant.
 */
class PlatformAndTenantLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdminA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->superAdminA = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    /* ------------------------------------------------ admin platform --- */

    public function test_a_tenant_super_admin_cannot_manage_apk_releases_or_tenants(): void
    {
        $this->assertFalse($this->superAdminA->isPlatformAdmin());

        $this->actingAs($this->superAdminA)->get(route('admin.mobile-app.index'))->assertForbidden();
        $this->actingAs($this->superAdminA)->get(route('admin.platform.tenants.index'))->assertForbidden();
        $this->actingAs($this->superAdminA)
            ->post(route('admin.platform.tenants.store'), $this->newTenantPayload())
            ->assertForbidden();
        $this->assertSame(1, Tenant::count());

        $this->actingAs($this->superAdminA)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee(route('admin.mobile-app.index'))
            ->assertDontSee(route('admin.platform.tenants.index'));
    }

    public function test_a_platform_admin_manages_apk_releases_and_tenants(): void
    {
        Artisan::call('platform:admin', ['email' => 'ADMIN@paketpas.test']);
        $platform = $this->superAdminA->fresh();
        $this->assertTrue($platform->isPlatformAdmin());

        $this->actingAs($platform)->get(route('admin.mobile-app.index'))->assertOk();
        $this->actingAs($platform)->get(route('admin.platform.tenants.index'))->assertOk()->assertSee('Tenant 1');

        Artisan::call('platform:admin', ['email' => 'admin@paketpas.test', '--revoke' => true]);
        $this->assertFalse($this->superAdminA->fresh()->isPlatformAdmin());
    }

    public function test_platform_admin_cannot_be_granted_through_the_user_form(): void
    {
        $user = User::factory()->create(['role_id' => $this->superAdminA->role_id]);

        $this->actingAs($this->superAdminA)->put(route('admin.users.update', $user), [
            'name' => $user->name, 'email' => $user->email, 'role_id' => $user->role_id,
            'is_active' => 1, 'is_platform_admin' => 1,
        ]);

        $this->assertFalse($user->fresh()->isPlatformAdmin());
    }

    public function test_a_tenant_super_admin_cannot_take_over_a_platform_admin_account(): void
    {
        $platform = User::factory()->create(['role_id' => $this->superAdminA->role_id, 'is_active' => true]);
        $platform->forceFill(['is_platform_admin' => true])->save();
        $before = $platform->password;

        $this->actingAs($this->superAdminA)->get(route('admin.users.edit', $platform))->assertForbidden();
        $this->actingAs($this->superAdminA)->put(route('admin.users.update', $platform), [
            'name' => 'Diambil', 'email' => $platform->email, 'role_id' => $platform->role_id,
            'is_active' => 1, 'password' => 'sandi-baru-123', 'password_confirmation' => 'sandi-baru-123',
        ])->assertForbidden();
        $this->actingAs($this->superAdminA)->delete(route('admin.users.destroy', $platform));

        $this->assertSame($before, $platform->fresh()->password);
        $this->assertNotNull($platform->fresh());
    }

    /* ----------------------------------------------- tenant baru --- */

    public function test_the_command_creates_a_tenant_with_roles_and_a_first_admin(): void
    {
        $this->assertSame(0, Artisan::call('tenant:create', [
            'name' => 'Klien Baru', '--admin-email' => 'Pemilik@Klien-Baru.test', '--password' => 'rahasia-123',
        ]));

        $tenant = Tenant::where('slug', 'klien-baru')->firstOrFail();
        $admin = User::query()->withoutGlobalScope(TenantScope::class)->where('email', 'pemilik@klien-baru.test')->firstOrFail();

        $this->assertSame($tenant->id, $admin->tenant_id);
        $this->assertFalse($admin->isPlatformAdmin());
        $this->assertTrue(Role::query()->withoutGlobalScope(TenantScope::class)->whereKey($admin->role_id)->value('is_super_admin'));
        $this->assertSame(3, Role::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->count());
        // Role tenant #1 tidak tersentuh.
        $this->assertSame(3, Role::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', 1)->count());

        // Admin baru bisa login dan hanya melihat datanya sendiri (kosong).
        app(TenantContext::class)->run(1, fn () => $this->product('SKU-A', 'Barang milik A'));
        $this->post('/login', ['email' => 'pemilik@klien-baru.test', 'password' => 'rahasia-123'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
        $this->get(route('admin.products.index'))->assertOk()->assertDontSee('Barang milik A');
    }

    public function test_the_command_refuses_an_email_that_is_already_used(): void
    {
        $this->assertSame(1, Artisan::call('tenant:create', [
            'name' => 'Klien Baru', '--admin-email' => 'admin@paketpas.test', '--password' => 'rahasia-123',
        ]));
        $this->assertSame(1, Tenant::count());
    }

    public function test_the_platform_screen_creates_a_tenant_and_a_stock_api_token(): void
    {
        $platform = $this->platformAdmin();

        $this->actingAs($platform)
            ->post(route('admin.platform.tenants.store'), $this->newTenantPayload())
            ->assertSessionHasNoErrors();

        $tenant = Tenant::where('slug', 'toko-maju')->firstOrFail();
        $this->assertTrue($tenant->is_active);

        $response = $this->actingAs($platform)
            ->post(route('admin.platform.tenants.stock-api-token', $tenant))
            ->assertSessionHasNoErrors();
        $token = session('stock_api_token')['token'];

        $this->assertSame($tenant->id, Tenant::findByStockApiToken($token)?->id);
        $this->assertNotSame($token, $tenant->fresh()->stock_api_token_hash);
    }

    public function test_a_platform_admin_cannot_deactivate_their_own_tenant(): void
    {
        $platform = $this->platformAdmin();

        $this->actingAs($platform)
            ->put(route('admin.platform.tenants.update', 1), ['name' => 'Tenant 1', 'is_active' => 0])
            ->assertSessionHasErrors('is_active');

        $this->assertTrue(Tenant::find(1)->is_active);
    }

    /* ------------------------------------------- tenant nonaktif --- */

    public function test_an_inactive_tenant_cannot_log_in_on_the_web_and_open_sessions_end(): void
    {
        $tenant = $this->tenantWithAdmin('klien-b', 'admin@klien-b.test');

        $this->post('/login', ['email' => 'admin@klien-b.test', 'password' => 'password'])
            ->assertRedirect(route('admin.dashboard', absolute: false));

        $tenant->update(['is_active' => false]);

        // Request berikutnya memuat ulang pengguna dari sesi, seperti di server.
        $this->app['auth']->forgetGuards();
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post('/login', ['email' => 'admin@klien-b.test', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_inactive_tenant_cannot_use_the_mobile_app(): void
    {
        $tenant = $this->tenantWithAdmin('klien-b', 'admin@klien-b.test');

        $token = $this->postJson('/api/mobile/login', ['email' => 'admin@klien-b.test', 'password' => 'password'])
            ->assertOk()
            ->json('token');
        $this->withToken($token)->getJson('/api/mobile/me')->assertOk();

        $tenant->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/mobile/me')->assertUnauthorized();
        $this->postJson('/api/mobile/login', ['email' => 'admin@klien-b.test', 'password' => 'password'])
            ->assertUnprocessable();
    }

    public function test_an_inactive_tenant_stock_api_tokens_are_refused(): void
    {
        config(['stock_api.enabled' => true, 'stock_api.token' => 'token-lama-a']);
        StockApiAllowedIp::create(['ip_address' => '127.0.0.1', 'label' => 'A', 'is_active' => true]);
        $tenant = $this->tenantWithAdmin('klien-b', 'admin@klien-b.test');
        app(TenantContext::class)->run($tenant->id, fn () => StockApiAllowedIp::create(['ip_address' => '127.0.0.1', 'is_active' => true]));
        $tenant->forceFill(['stock_api_token_hash' => hash('sha256', 'token-b')])->save();

        $this->withToken('token-b')->getJson('/api/v1/stocks')->assertOk();
        $tenant->update(['is_active' => false]);
        $this->withToken('token-b')->getJson('/api/v1/stocks')->assertUnauthorized();

        // Token lama dari .env ikut mati bila tenant #1 dinonaktifkan.
        $this->withToken('token-lama-a')->getJson('/api/v1/stocks')->assertOk();
        Tenant::find(1)->update(['is_active' => false]);
        $this->withToken('token-lama-a')->getJson('/api/v1/stocks')->assertUnauthorized();
    }

    public function test_an_inactive_tenant_attendance_machine_is_refused(): void
    {
        $tenant = $this->tenantWithAdmin('klien-b', 'admin@klien-b.test');
        app(TenantContext::class)->run($tenant->id, fn () => AttendanceDevice::create([
            'name' => 'Pintu B', 'serial_number' => 'SN-B-1', 'is_active' => true,
        ]));

        $this->get('/iclock/getrequest?SN=SN-B-1')->assertOk();
        $tenant->update(['is_active' => false]);
        $this->get('/iclock/getrequest?SN=SN-B-1')->assertStatus(401);
    }

    /* ------------------------------------------------- unggahan --- */

    public function test_new_uploads_go_to_a_per_tenant_folder(): void
    {
        Storage::fake('public');

        $this->actingAs($this->superAdminA)->post(route('admin.products.store'), [
            'type' => 'single', 'sku' => 'IMG-1', 'name' => 'Kaos', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => 1,
            'image' => UploadedFile::fake()->image('kaos.jpg', 300, 300),
        ])->assertSessionHasNoErrors();

        $path = Product::where('sku', 'IMG-1')->value('image_path');
        $this->assertStringStartsWith('tenants/1/products/', $path);
        Storage::disk('public')->assertExists($path);

        $tenant = $this->tenantWithAdmin('klien-b', 'admin@klien-b.test');
        $this->assertSame('tenants/'.$tenant->id.'/products',
            app(TenantContext::class)->run($tenant->id, fn () => app(TenantContext::class)->storageDir('products')));
    }

    public function test_an_existing_file_path_keeps_working(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('products/lama.jpg', 'jpg');
        $product = $this->product('SKU-LAMA', 'Barang lama');
        $product->forceFill(['image_path' => 'products/lama.jpg'])->save();

        $this->assertStringEndsWith('/storage/products/lama.jpg', $product->fresh()->image_url);
    }

    /* ------------------------------------------------------ bantu --- */

    private function platformAdmin(): User
    {
        $this->superAdminA->forceFill(['is_platform_admin' => true])->save();

        return $this->superAdminA->fresh();
    }

    private function newTenantPayload(): array
    {
        return [
            'name' => 'Toko Maju', 'admin_name' => 'Bu Maju',
            'admin_email' => 'bu@toko-maju.test', 'admin_password' => 'rahasia-123',
        ];
    }

    private function tenantWithAdmin(string $slug, string $email): Tenant
    {
        $tenant = Tenant::create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);

        app(TenantContext::class)->run($tenant->id, function () use ($email) {
            $role = Role::create(['name' => 'Super Admin', 'slug' => 'super-admin', 'is_super_admin' => true]);
            User::factory()->create(['email' => $email, 'role_id' => $role->id, 'is_active' => true]);
        });

        return $tenant;
    }

    private function product(string $sku, string $name): Product
    {
        return Product::create(['sku' => $sku, 'name' => $name, 'unit' => 'pcs', 'type' => 'single', 'is_active' => true]);
    }
}
