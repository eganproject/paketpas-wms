<?php

namespace Tests\Feature\Frontend;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\InteractsWithBilling;
use Tests\TestCase;

/**
 * Jembatan JSON untuk tampilan Next.js: controller admin yang sama,
 * jawaban JSON, dengan hak akses, tenant, dan mode hanya-baca yang sama.
 */
class FrontendAdapterTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    protected function next(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, $uri, $data, [
            'X-Paketpas-Client' => 'next',
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
    }

    protected function product(string $sku, array $attributes = []): Product
    {
        return Product::create($attributes + ['sku' => $sku, 'name' => 'Barang '.$sku, 'unit' => 'pcs', 'min_stock' => 0]);
    }

    public function test_a_browser_without_the_header_gets_the_redirect_page(): void
    {
        $this->actingAs($this->admin)->get(route('admin.products.index'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    public function test_view_response_becomes_json_with_view_name_and_data(): void
    {
        $this->product('KAOS-1', ['name' => 'Kaos Polos']);

        $this->actingAs($this->admin);
        $response = $this->next('GET', route('admin.products.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.products.index')
            ->assertJsonPath('data.products.data.0.sku', 'KAOS-1')
            ->assertJsonPath('data.products.meta.current_page', 1)
            ->assertJsonStructure(['view', 'data' => ['products' => ['data', 'meta'], 'summary'], 'flash']);

        $this->assertArrayNotHasKey('errors', $response->json('data'));
        $this->assertArrayNotHasKey('__env', $response->json('data'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_guest_gets_401_not_a_redirect(): void
    {
        $this->next('GET', route('admin.products.index'))->assertUnauthorized();
        $this->next('GET', route('admin.frontend.session'))->assertUnauthorized();
    }

    public function test_missing_permission_gets_403(): void
    {
        $role = Role::create(['name' => 'Hanya Beranda', 'slug' => 'hanya-beranda']);
        $role->permissions()->sync(Permission::where('slug', 'dashboard.view')->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user);
        $this->next('GET', route('admin.users.index'))->assertForbidden();
    }

    public function test_redirect_with_flash_becomes_json_and_flash_is_not_repeated(): void
    {
        $this->actingAs($this->admin);

        $this->next('POST', route('admin.products.store'), [
            'sku' => 'BARU-1', 'name' => 'Barang Baru', 'unit' => 'pcs', 'min_stock' => 0,
        ])->assertOk()
            ->assertJsonStructure(['redirect', 'flash' => ['success']]);

        $this->assertDatabaseHas('products', ['sku' => 'BARU-1']);

        // Pesan sudah diserahkan; halaman berikutnya tidak memunculkannya lagi.
        $this->next('GET', route('admin.products.index'))->assertOk()->assertJsonPath('flash', []);
    }

    public function test_validation_error_is_422_json(): void
    {
        $this->actingAs($this->admin);

        $this->next('POST', route('admin.products.store'), ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku', 'name']);
    }

    public function test_cost_is_hidden_from_users_who_cannot_see_it_in_blade(): void
    {
        $this->product('HPP-1', ['cost' => 12500]);

        $role = Role::create(['name' => 'Lihat Barang', 'slug' => 'lihat-barang']);
        $role->permissions()->sync(Permission::whereIn('slug', ['products.view'])->pluck('id'));
        $viewer = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($viewer);
        $row = $this->next('GET', route('admin.products.index'))->assertOk()->json('data.products.data.0');
        $this->assertSame('HPP-1', $row['sku']);
        $this->assertArrayNotHasKey('cost', $row);

        $this->actingAs($this->admin);
        $row = $this->next('GET', route('admin.products.index'))->assertOk()->json('data.products.data.0');
        $this->assertArrayHasKey('cost', $row);
    }

    public function test_profit_and_cost_follow_the_field_permissions(): void
    {
        $role = Role::create(['name' => 'Pemilik Laporan', 'slug' => 'pemilik-laporan']);
        $role->permissions()->sync(Permission::whereIn('slug', ['owner-reports.view', 'prices.view', 'prices.update', 'fields.selling_price'])->pluck('id'));
        $owner = User::factory()->create(['role_id' => $role->id]);
        $data = ['rows' => [['profit' => 100, 'margin' => 10, 'min_margin_percent' => 5, 'cost' => 50]]];

        // Tanpa fields.profit/fields.cost: laba dan HPP tersembunyi di halaman mana pun,
        // termasuk Ringkasan Bisnis.
        $row = (new \App\Support\Frontend\ViewDataSerializer($owner, 'admin.reports.owner'))->viewData($data)['rows'][0];
        $this->assertSame([], $row);

        // Halaman harga: batas margin terlihat oleh prices.update, laba tidak.
        $row = (new \App\Support\Frontend\ViewDataSerializer($owner, 'admin.channels.prices.index'))->viewData($data)['rows'][0];
        $this->assertSame(['min_margin_percent' => 5], $row);

        // Dengan izin data sensitif: semuanya terlihat.
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('slug', ['fields.profit', 'fields.cost'])->pluck('id'));
        $owner = $owner->fresh();
        $row = (new \App\Support\Frontend\ViewDataSerializer($owner, 'admin.channels.profit.index'))->viewData($data)['rows'][0];
        $this->assertSame($data['rows'][0], $row);
    }

    public function test_dates_are_written_in_jakarta_time(): void
    {
        $inbound = new \App\Models\Inbound;
        $inbound->forceFill(['date' => '2026-12-16', 'posted_at' => '2026-12-16 06:30:00']);

        $row = (new \App\Support\Frontend\ViewDataSerializer($this->admin))->viewData(['inbound' => $inbound])['inbound'];

        // Laravel sendiri akan menulis "2026-12-15T17:00:00.000000Z".
        $this->assertSame('2026-12-16', $row['date']);
        $this->assertSame('2026-12-16T06:30:00+07:00', $row['posted_at']);
    }

    public function test_secrets_are_never_sent(): void
    {
        $this->actingAs($this->admin);
        $json = json_encode($this->next('GET', route('admin.users.index'))->assertOk()->json());

        $this->assertStringNotContainsString('remember_token', $json);
        $this->assertStringNotContainsString('"password"', $json);
    }

    public function test_tenant_data_stays_with_its_tenant(): void
    {
        $this->product('SKU-A', ['name' => 'Barang Milik A']);

        $tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        $adminB = app(TenantContext::class)->run($tenantB->id, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);
            $this->product('SKU-B', ['name' => 'Rahasia Klien B']);

            return User::factory()->create(['email' => 'b@klien-b.test', 'role_id' => $role->id]);
        });

        $this->actingAs($this->admin);
        $json = json_encode($this->next('GET', route('admin.products.index'))->json());
        $this->assertStringContainsString('Barang Milik A', $json);
        $this->assertStringNotContainsString('Rahasia Klien B', $json);

        $this->actingAs($adminB);
        $json = json_encode($this->next('GET', route('admin.products.index'))->json());
        $this->assertStringContainsString('Rahasia Klien B', $json);
        $this->assertStringNotContainsString('Barang Milik A', $json);

        $session = $this->next('GET', route('admin.frontend.session'))->assertOk();
        $session->assertJsonPath('tenant.name', 'Klien B');
    }

    public function test_read_only_tenant_gets_423_on_writes(): void
    {
        $tenant = Tenant::findOrFail(1);
        $this->subscribe($tenant);
        $this->manager()->cancelNow($this->sub($tenant));

        $this->actingAs($this->admin);
        $this->next('POST', route('admin.products.store'), ['sku' => 'X', 'name' => 'X', 'unit' => 'pcs'])
            ->assertStatus(423)
            ->assertJsonPath('read_only', true);

        $this->next('GET', route('admin.frontend.session'))
            ->assertOk()
            ->assertJsonPath('billing.read_only', true);
    }

    public function test_session_endpoint_lists_user_permissions_and_menu(): void
    {
        $this->actingAs($this->admin);

        $response = $this->next('GET', route('admin.frontend.session'))
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@paketpas.test')
            ->assertJsonStructure(['user', 'tenant', 'permissions', 'navigation' => [['key', 'items']], 'csrf_token']);

        $this->assertContains('products.view', $response->json('permissions'));

        $hrefs = collect($response->json('navigation'))->flatMap(fn ($s) => collect($s['items'])->pluck('href'));
        $this->assertContains('/admin/products', $hrefs->all());

        // Ctrl K mencari per tab dengan kata kunci tab itu sendiri.
        $tabs = collect($response->json('navigation'))->flatMap(fn ($s) => collect($s['items'])->flatMap(fn ($i) => $i['tabs']));
        $handover = $tabs->firstWhere('href', '/admin/outbounds/handover');
        $this->assertStringContainsString('kurir', $handover['keywords']);
        $this->assertStringNotContainsString('shopee', $handover['keywords']);
    }

    public function test_session_menu_follows_permissions(): void
    {
        $role = Role::create(['name' => 'Hanya Barang', 'slug' => 'hanya-barang']);
        $role->permissions()->sync(Permission::where('slug', 'products.view')->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user);
        $response = $this->next('GET', route('admin.frontend.session'))->assertOk();

        $this->assertSame(['products.view'], $response->json('permissions'));
        $hrefs = collect($response->json('navigation'))->flatMap(fn ($s) => collect($s['items'])->pluck('href'))->all();
        $this->assertNotContains('/admin/users', $hrefs);
    }

    public function test_app_shell_requires_login(): void
    {
        $this->get('/app')->assertRedirect(route('login'));
        $this->get('/app/products')->assertRedirect(route('login'));
    }

    public function test_app_shell_serves_built_pages_and_blocks_path_traversal(): void
    {
        $root = storage_path('frontend-test-'.uniqid());
        mkdir($root.'/products', 0777, true);
        file_put_contents($root.'/index.html', '<html>beranda</html>');
        file_put_contents($root.'/products.html', '<html>barang</html>');
        file_put_contents($root.'/products.txt', 'rsc');
        file_put_contents($root.'/404.html', '<html>tidak ada</html>');
        file_put_contents(storage_path('rahasia.txt'), 'rahasia');

        config(['frontend.root' => $root]);

        try {
            $this->actingAs($this->admin);
            $this->get('/app')->assertOk()->assertSee('beranda');
            $this->get('/app/products')->assertOk()->assertSee('barang')->assertHeader('Cache-Control', 'no-cache, private');
            $this->get('/app/products.txt')->assertOk()->assertSee('rsc');
            $this->get('/app/tidak-ada')->assertNotFound()->assertSee('tidak ada');
            $this->get('/app/..%2Frahasia.txt')->assertNotFound()->assertDontSee('rahasia');
        } finally {
            @unlink(storage_path('rahasia.txt'));
            array_map('unlink', glob($root.'/*.*'));
            @rmdir($root.'/products');
            @rmdir($root);
        }
    }

    public function test_login_opens_the_new_view(): void
    {
        $this->post('/login', ['email' => 'admin@paketpas.test', 'password' => 'password'])->assertRedirect('/app');
    }

    public function test_old_admin_addresses_lead_to_the_same_page_in_the_new_view(): void
    {
        $this->assertSame('/app/products/detail/edit?id=5', \App\Http\Controllers\Frontend\AppShellController::appUrlFor('admin/products/5/edit'));
        $this->assertSame('/app?tab=a', \App\Http\Controllers\Frontend\AppShellController::appUrlFor('admin', ['tab' => 'a']));

        $this->actingAs($this->admin);
        $html = $this->get(route('admin.products.index', ['search' => 'kaos']))->assertOk()->baseResponse->getContent();
        $this->assertStringContainsString('url=/app/products?search=kaos', $html);
    }
}
