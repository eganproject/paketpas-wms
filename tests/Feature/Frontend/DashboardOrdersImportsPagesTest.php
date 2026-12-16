<?php

namespace Tests\Feature\Frontend;

use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPoPeriod;
use App\Models\Role;
use App\Models\ShipmentImport;
use App\Models\ShipmentOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderPlanner;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Dashboard, Pesanan, Import Resi, dan Lama PO
 * di tampilan Next.js (frontend/src/app/{page,orders,imports,po-periods}).
 */
class DashboardOrdersImportsPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected ShipmentImport $import;

    protected const HEADER = ['Order ID', 'Tracking ID', 'Seller SKU', 'Quantity', 'Normal or Pre-order', 'Created Time', 'Paid Time', 'Delivery Option'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-12 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $po = Product::create(['sku' => 'HELENA', 'name' => 'Helena', 'unit' => 'pcs', 'min_stock' => 0]);
        Product::create(['sku' => 'KALEA', 'name' => 'Kalea', 'unit' => 'pcs', 'min_stock' => 0]);
        ProductPoPeriod::create(['product_id' => $po->id, 'starts_at' => '2026-01-01 00:00', 'days' => 7, 'note' => 'ikut TikTok']);

        $this->importCsv([
            // PO 7 hari dibayar 5 Juni 15:00 -> batas 12 Juni 15:00: hari ini.
            ['1', 'JX01', 'HELENA', '2', 'Pre-order', '05/06/2026 15:00:00', '05/06/2026 15:00:00', 'J&T Express'],
            // Normal, SKU terdaftar.
            ['2', 'JX02', 'KALEA', '1', 'Normal', '12/06/2026 08:00:00', '12/06/2026 08:00:00', 'J&T Express'],
            // SKU belum terdaftar.
            ['3', 'JX03', 'ASING-1', '1', 'Normal', '12/06/2026 08:00:00', '12/06/2026 08:00:00', 'J&T Express'],
        ]);
        $this->import = ShipmentImport::latest('id')->firstOrFail();
        // Kolom ekspedisi tidak ada di contoh berkas; isi langsung.
        ShipmentOrder::query()->update(['courier' => 'J&T Express']);

        app(OrderPlanner::class)->refresh(force: true);
    }

    protected function importCsv(array $rows): void
    {
        $csv = collect([self::HEADER, ...$rows])->map(fn (array $row) => implode(',', $row))->implode("\n");
        $path = tempnam(sys_get_temp_dir(), 'tiktok').'.csv';
        file_put_contents($path, $csv);

        $this->actingAs($this->admin)->post(route('admin.imports.store'), [
            'file' => new UploadedFile($path, 'Untuk Dikirim.csv', 'text/csv', null, true),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    protected function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    protected function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Terbatas', 'slug' => 'terbatas', 'is_super_admin' => false]);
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

        // Tampilan Blade tidak berubah: tidak ada data grafik tambahan.
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertViewMissing('trend');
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
                'imports', 'couriers',
            ]]);
    }

    public function test_deadline_pages_send_buckets_day_detail_and_production_plan(): void
    {
        $index = $this->next(route('admin.orders.deadlines'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.orders.deadlines')
            ->assertJsonPath('data.buckets.today.total', 1)
            ->assertJsonStructure(['data' => ['now', 'buckets', 'days' => [['day', 'total']], 'leadTimes', 'orders' => ['data', 'meta'], 'month', 'view']]);
        $this->assertSame('2026-06-12', substr($index->json('data.days.0.day'), 0, 10));

        $this->next(route('admin.orders.deadlines.day', '2026-06-12'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.orders.deadline-day')
            ->assertJsonPath('data.summary.total', 1)
            ->assertJsonStructure(['data' => ['day', 'totals', 'products' => [['sku', 'ordered', 'stock']], 'stores', 'couriers', 'leadTimes', 'orders' => ['data', 'meta']]]);

        $production = $this->next(route('admin.orders.deadlines.production', ['tanggal' => '2026-06-12']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.orders.deadline-production')
            ->assertJsonCount(1, 'data.plan.dates')
            ->assertJsonStructure(['data' => ['plan' => ['rows', 'totals' => ['needed', 'covered', 'short']], 'description', 'mode', 'now']]);
        // Halaman membaca tanggal dari 10 karakter pertama (zona Asia/Jakarta).
        $this->assertStringStartsWith('2026-06-12', $production->json('data.plan.dates.0'));
        $this->assertSame(2, collect($production->json('data.plan.rows'))->first()['days']['2026-06-12']);
    }

    public function test_priority_page_sends_open_counts(): void
    {
        $this->next(route('admin.orders.priority'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.orders.priority')
            ->assertJsonStructure(['data' => ['openLocked', 'openMismatch']]);
    }

    /* ------------------------------------------------------- import resi -- */

    public function test_import_pages_send_batches_detail_and_reports(): void
    {
        $this->next(route('admin.imports.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.imports.index')
            ->assertJsonStructure(['data' => ['orders' => ['data' => [['tracking_number', 'items', 'is_fully_matched']], 'meta'], 'marketplaces', 'couriers']]);

        $this->next(route('admin.imports.batches'))
            ->assertOk()
            ->assertJsonPath('data.imports.data.0.id', $this->import->id)
            ->assertJsonStructure(['data' => ['imports' => ['data' => [['filename', 'order_count', 'item_count', 'unmatched_sku_count', 'failed_row_count', 'created_at']], 'meta']]]);

        $this->next(route('admin.imports.show', $this->import))
            ->assertOk()
            ->assertJsonPath('view', 'admin.imports.show')
            ->assertJsonPath('data.import.order_count', 3)
            ->assertJsonStructure(['data' => ['import' => ['filename', 'detected_columns'], 'orders' => ['data' => [['tracking_number', 'stage']], 'meta']]]);

        $this->next(route('admin.imports.create'))->assertOk()->assertJsonPath('view', 'admin.imports.create');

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

    public function test_upload_through_next_returns_a_redirect_to_the_batch(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tiktok').'.csv';
        file_put_contents($path, implode("\n", [implode(',', self::HEADER), '9,JX09,KALEA,1,Normal,12/06/2026 08:00:00,12/06/2026 08:00:00,JNE']));

        $response = $this->actingAs($this->admin)->post(route('admin.imports.store'), [
            'file' => new UploadedFile($path, 'baru.csv', 'text/csv', null, true),
        ], ['Accept' => 'application/json', 'X-Paketpas-Client' => 'next', 'X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $this->assertStringContainsString('/admin/imports/', $response->json('redirect'));
    }

    public function test_upload_validation_comes_back_as_field_errors(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.imports.store'), [], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    /* ----------------------------------------------------------- lama PO -- */

    public function test_po_periods_page_sends_owners_periods_and_settings(): void
    {
        $response = $this->next(route('admin.po-periods.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.po-periods.index')
            ->assertJsonStructure(['data' => ['owners' => ['data' => [['key', 'name', 'detail']], 'meta'], 'periods', 'normalDays', 'missing', 'missingOrders', 'now']]);

        $periods = collect($response->json('data.periods'))->flatten(1);
        $this->assertSame('ikut TikTok', $periods->first()['note']);
    }

    public function test_po_period_validation_comes_back_as_field_errors(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.po-periods.store'), ['owners' => [], 'days' => ''], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['owners', 'days']);
    }

    /* ------------------------------------------------- hak akses, tenant -- */

    public function test_permissions_are_enforced_on_json_requests(): void
    {
        $viewer = $this->userWith(['dashboard.view']);
        $this->next(route('admin.dashboard'), $viewer)->assertOk();
        foreach (['admin.orders.index', 'admin.orders.packing', 'admin.orders.deadlines', 'admin.imports.index', 'admin.imports.batches', 'admin.po-periods.index'] as $route) {
            $this->next(route($route), $viewer)->assertForbidden();
        }

        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $this->next(route('admin.imports.batches'), $staff)->assertOk();
        $this->actingAs($staff)
            ->deleteJson(route('admin.imports.destroy', $this->import), [], ['X-Paketpas-Client' => 'next'])
            ->assertForbidden();
    }

    public function test_orders_and_imports_stay_with_their_tenant(): void
    {
        $tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        $adminB = app(TenantContext::class)->run($tenantB->id, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);
            $user = User::factory()->create(['email' => 'b@klien-b.test', 'role_id' => $role->id]);
            $import = ShipmentImport::create(['filename' => 'rahasia-b.xlsx', 'user_id' => $user->id]);
            ShipmentOrder::create(['shipment_import_id' => $import->id, 'tracking_number' => 'RAHASIA-B', 'order_number' => 'B-1', 'courier' => 'JNE']);

            return $user;
        });

        foreach (['admin.orders.index', 'admin.imports.batches', 'admin.imports.index'] as $route) {
            $json = json_encode($this->next(route($route, ['range' => 'semua']))->json());
            $this->assertStringNotContainsString('RAHASIA-B', $json);
            $this->assertStringNotContainsString('rahasia-b.xlsx', $json);
        }

        $json = json_encode($this->next(route('admin.orders.index', ['range' => 'semua']), $adminB)->json());
        $this->assertStringContainsString('RAHASIA-B', $json);
        $this->assertStringNotContainsString('JX01', $json);

        $this->next(route('admin.imports.show', $this->import), $adminB)->assertNotFound();
    }
}
