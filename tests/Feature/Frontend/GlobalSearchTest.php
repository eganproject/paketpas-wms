<?php

namespace Tests\Feature\Frontend;

use App\Models\Employee;
use App\Models\Inbound;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShipmentOrder;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Pencarian data dari Ctrl K: hanya jenis data yang boleh dilihat, hanya
 * tenant sendiri, jumlah baris dibatasi, dan jumlah kueri tetap kecil.
 */
class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        ShipmentOrder::create(['tracking_number' => 'JX0001234', 'order_number' => '2612AB', 'buyer_name' => 'Rina', 'courier' => 'JNE']);
        ShipmentOrder::create(['tracking_number' => 'SPX999', 'order_number' => 'JX-LAIN', 'courier' => 'SPX']);
        Product::create(['sku' => 'KAOS-JX-01', 'name' => 'Kaos Polos Hitam', 'stock' => 12]);
        Supplier::create(['code' => 'SUP-0001', 'name' => 'Konveksi Jaya']);
        Employee::create(['code' => 'K-01', 'name' => 'Budi Santoso', 'position' => 'Packer']);
    }

    private function search(string $q, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson(route('admin.frontend.search', ['q' => $q]), ['X-Paketpas-Client' => 'next']);
    }

    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Terbatas', 'slug' => 'terbatas-'.uniqid(), 'is_super_admin' => false]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_finds_orders_by_tracking_or_order_number_prefix_in_any_case(): void
    {
        $groups = collect($this->search('jx00')->assertOk()->json('groups'))->keyBy('key');

        $this->assertSame(['JX0001234'], collect($groups['orders']['items'])->pluck('title')->all());
        $href = $groups['orders']['items'][0]['href'];
        $this->assertStringContainsString('/admin/orders?', $href);
        $this->assertStringContainsString('range=semua', $href);
        $this->assertStringContainsString('buka=', $href);

        // Nomor pesanan juga dicocokkan dari awal.
        $byNumber = collect($this->search('JX-L')->json('groups'))->keyBy('key');
        $this->assertSame(['SPX999'], collect($byNumber['orders']['items'])->pluck('title')->all());
    }

    public function test_finds_products_suppliers_and_employees_by_part_of_name(): void
    {
        $groups = collect($this->search('polos')->json('groups'))->keyBy('key');
        $this->assertSame('Kaos Polos Hitam', $groups['products']['items'][0]['title']);
        $this->assertStringContainsString('KAOS-JX-01', $groups['products']['items'][0]['subtitle']);

        $this->assertSame('Konveksi Jaya', collect($this->search('jaya')->json('groups'))->keyBy('key')['suppliers']['items'][0]['title']);
        $this->assertSame('Budi Santoso', collect($this->search('santoso')->json('groups'))->keyBy('key')['employees']['items'][0]['title']);
    }

    public function test_finds_documents_by_code_prefix(): void
    {
        $inbound = Inbound::create(['code' => 'IN-202612-0042', 'date' => '2026-12-15', 'status' => Inbound::STATUS_DRAFT]);

        $groups = collect($this->search('in-202612')->assertOk()->json('groups'))->keyBy('key');
        $item = $groups['inbounds']['items'][0];
        $this->assertSame('IN-202612-0042', $item['title']);
        $this->assertStringEndsWith('/admin/inbounds/'.$inbound->id, $item['href']);
    }

    public function test_short_query_returns_nothing(): void
    {
        $this->search('j')->assertOk()->assertExactJson(['query' => 'j', 'groups' => []]);
    }

    public function test_only_searches_what_the_user_may_view(): void
    {
        $user = $this->userWith(['products.view']);
        $keys = collect($this->search('jx', $user)->json('groups'))->pluck('key')->all();

        $this->assertSame(['products'], $keys);
    }

    public function test_results_are_limited_and_queries_stay_few(): void
    {
        foreach (range(1, 12) as $i) {
            ShipmentOrder::create(['tracking_number' => sprintf('JX9%03d', $i), 'order_number' => 'N'.$i, 'courier' => 'JNE']);
        }

        DB::enableQueryLog();
        $groups = collect($this->search('JX9')->json('groups'))->keyBy('key');
        $queries = count(DB::getQueryLog());

        $this->assertCount(5, $groups['orders']['items']);
        // Satu kueri per jenis data ditambah sesi/izin: tidak bertambah
        // dengan jumlah baris yang cocok.
        $this->assertLessThan(25, $queries);
    }

    public function test_other_tenants_data_never_appears(): void
    {
        $tenant = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        app(TenantContext::class)->run($tenant->id, function () {
            ShipmentOrder::create(['tracking_number' => 'JXRAHASIA', 'order_number' => 'B-1', 'courier' => 'JNE']);
            Product::create(['sku' => 'RAHASIA-B', 'name' => 'Barang Rahasia', 'stock' => 1]);
        });

        $json = json_encode($this->search('JXRA')->json()).json_encode($this->search('rahasia')->json());
        $this->assertStringNotContainsString('JXRAHASIA', $json);
        $this->assertStringNotContainsString('Barang Rahasia', $json);
    }
}
