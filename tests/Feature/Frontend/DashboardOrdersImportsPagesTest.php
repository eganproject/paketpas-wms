<?php

namespace Tests\Feature\Frontend;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShipmentOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderPlanner;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\SeedsShipmentOrders;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Dashboard, Pesanan, dan laporan resi di
 * tampilan Next.js (frontend/src/app/{page,orders,imports}).
 */
class DashboardOrdersImportsPagesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsShipmentOrders;

    protected User $admin;

    protected const HEADER = ['Order ID', 'Tracking ID', 'Seller SKU', 'Quantity', 'Created Time', 'Paid Time', 'Delivery Option'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-12 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        Product::create(['sku' => 'HELENA', 'name' => 'Helena', 'unit' => 'pcs', 'min_stock' => 0]);
        Product::create(['sku' => 'KALEA', 'name' => 'Kalea', 'unit' => 'pcs', 'min_stock' => 0]);

        $this->seedOrdersFromRows([
            self::HEADER,
            // Dibayar 10 Juni 15:00, aturan 2 hari -> batas 12 Juni 15:00: hari ini.
            ['1', 'JX01', 'HELENA', '2', '10/06/2026 15:00:00', '10/06/2026 15:00:00', 'J&T Express'],
            // SKU terdaftar.
            ['2', 'JX02', 'KALEA', '1', '12/06/2026 08:00:00', '12/06/2026 08:00:00', 'J&T Express'],
            // SKU belum terdaftar.
            ['3', 'JX03', 'ASING-1', '1', '12/06/2026 08:00:00', '12/06/2026 08:00:00', 'J&T Express'],
        ]);
        // Kolom ekspedisi tidak ada di contoh berkas; isi langsung.
        ShipmentOrder::query()->update(['courier' => 'J&T Express']);

        app(OrderPlanner::class)->refresh(force: true);
    }


    protected function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    protected function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Terbatas', 'slug' => 'terbatas-'.uniqid(), 'is_super_admin' => false]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));

        return User::factory()->create(['role_id' => $role->id]);
    }

    /* -------------------------------------------------------- dashboard -- */

    public function test_dashboard_sends_stats_and_a_fourteen_day_trend_only_to_next(): void
    {
        $response = $this->next(route('admin.dashboard'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.dashboard')
            ->assertJsonStructure(['data' => [
                'stats', 'range', 'periodLabel', 'waybills', 'lowStockProducts', 'movements', 'couriers', 'pendingOutbounds',
                'trend' => [['date', 'inbound', 'outbound', 'orders']],
            ]]);

        $trend = $response->json('data.trend');
        $this->assertCount(14, $trend);
        $this->assertSame('2026-06-12', end($trend)['date']);
        $this->assertSame(3, end($trend)['orders']);

    }

    /* ---------------------------------------------------------- pesanan -- */

    public function test_orders_index_sends_computed_order_fields(): void
    {
        $response = $this->next(route('admin.orders.index', ['range' => 'semua']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.orders.index')
            ->assertJsonStructure(['data' => [
                'orders' => ['data' => [[
                    'id', 'tracking_number', 'courier', 'items', 'stage', 'stage_label', 'is_cancelled', 'is_open',
                    'deadline_state' => ['text', 'tone'], 'order_kind', 'total_quantity', 'unmatched_skus', 'is_fully_matched',
                ]], 'meta'],
                'counts', 'planCounts',
            ]]);

        $rows = collect($response->json('data.orders.data'))->keyBy('tracking_number');
        $this->assertSame('belum-qc', $rows['JX01']['stage']);
        $this->assertSame(2, $rows['JX01']['total_quantity']);
        $this->assertSame(['ASING-1'], $rows['JX03']['unmatched_skus']);
        $this->assertFalse($rows['JX03']['is_fully_matched']);
        $this->assertTrue($rows['JX02']['is_fully_matched']);
    }

    public function test_cancel_validation_comes_back_as_field_errors(): void
    {
        $order = ShipmentOrder::where('tracking_number', 'JX02')->firstOrFail();

        $this->actingAs($this->admin)
            ->postJson(route('admin.imports.orders.cancel', $order), ['cancellation_reason' => ''], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cancellation_reason']);
    }

    public function test_packing_list_sends_rows_totals_and_waybills(): void
    {
        $this->next(route('admin.orders.packing', ['jenis' => 'semua']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.orders.packing')
            ->assertJsonPath('data.type', 'semua')
            ->assertJsonStructure(['data' => [
                'list' => ['totals' => ['orders', 'skus', 'ordered', 'scanned', 'remaining', 'unmatched']],
                'skuRows' => ['data' => [['sku', 'ordered', 'remaining', 'open_resi', 'matched']], 'meta'],
                'resi' => ['data', 'meta'],
                'couriers',
            ]]);
    }



    /* ----------------------------------------------------- laporan resi -- */

    public function test_waybill_report_pages_send_their_rows(): void
    {
        $this->next(route('admin.imports.daily'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.imports.daily')
            ->assertJsonStructure(['data' => ['filters' => ['range'], 'rows' => ['data', 'meta'], 'summary' => ['orders', 'awaiting'], 'couriers']]);

        $this->next(route('admin.imports.couriers'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.imports.couriers')
            ->assertJsonPath('data.couriers.data.0.courier', 'J&T Express')
            ->assertJsonStructure(['data' => ['range', 'couriers' => ['data' => [['courier', 'units', 'total', 'awaiting']], 'meta'], 'totals']]);
    }



    /* ----------------------------------------------------------- lama PO -- */



    /* ------------------------------------------------- hak akses, tenant -- */

    public function test_permissions_are_enforced_on_json_requests(): void
    {
        $viewer = $this->userWith(['dashboard.view']);
        $this->next(route('admin.dashboard'), $viewer)->assertOk();
        foreach (['admin.orders.index', 'admin.orders.packing', 'admin.imports.daily', 'admin.imports.couriers'] as $route) {
            $this->next(route($route), $viewer)->assertForbidden();
        }

        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $this->next(route('admin.orders.index'), $staff)->assertOk();
        $this->actingAs($this->userWith(['imports.view']))
            ->putJson(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => 3]], ['X-Paketpas-Client' => 'next'])
            ->assertForbidden();
    }

    public function test_orders_stay_with_their_tenant(): void
    {
        $tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        $adminB = app(TenantContext::class)->run($tenantB->id, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);
            $user = User::factory()->create(['email' => 'b@klien-b.test', 'role_id' => $role->id]);
            ShipmentOrder::create(['tracking_number' => 'RAHASIA-B', 'order_number' => 'B-1', 'courier' => 'JNE']);

            return $user;
        });

        foreach (['admin.orders.index', 'admin.orders.packing', 'admin.imports.daily'] as $route) {
            $json = json_encode($this->next(route($route, ['range' => 'semua']))->json());
            $this->assertStringNotContainsString('RAHASIA-B', $json);
        }

        $json = json_encode($this->next(route('admin.orders.index', ['range' => 'semua']), $adminB)->json());
        $this->assertStringContainsString('RAHASIA-B', $json);
        $this->assertStringNotContainsString('JX01', $json);

        $this->actingAs($adminB)
            ->getJson(route('admin.orders.lookup', ['resi' => 'JX01']), ['X-Paketpas-Client' => 'next'])
            ->assertNotFound();
    }
}
