<?php

namespace Tests\Feature\Tenancy;

use App\Models\Inbound;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShipmentImport;
use App\Models\ShipmentOrder;
use App\Models\StockApiAllowedIp;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StockReportService;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDB;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bukti bahwa klien A tidak bisa membaca atau menulis SKU, resi (AWB),
 * pesanan, dan stok milik klien B.
 *
 * Tenant A = tenant #1 (data lama + admin hasil seeder).
 * Tenant B = tenant #2 yang dibuat di sini dengan SKU dan resi YANG SAMA
 * persis, ditambah satu SKU dan satu resi yang hanya dimiliki B.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminA;

    protected User $adminB;

    protected Tenant $tenantB;

    protected Product $productA;

    protected Product $productB;

    protected Product $onlyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->adminA = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->productA = $this->product('SKU-SAMA', 'Barang Milik A', 7);
        $this->order('RESI-SAMA', 'INV-SAMA', $this->productA);

        $this->tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);

        $this->asB(function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);
            $this->adminB = User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]);

            $this->productB = $this->product('SKU-SAMA', 'Barang Milik B', 50);
            $this->onlyB = $this->product('SKU-B-SAJA', 'Rahasia Klien B', 9);
            $this->order('RESI-SAMA', 'INV-SAMA', $this->productB);
            $this->order('RESI-B-SAJA', 'INV-B-SAJA', $this->onlyB);
        });
    }

    /* ----------------------------------------------------------- SKU --- */

    public function test_same_sku_and_awb_may_exist_in_two_tenants_but_not_twice_in_one(): void
    {
        $this->assertSame(2, DB::table('products')->where('sku', 'SKU-SAMA')->count());
        $this->assertSame(2, DB::table('shipment_orders')->where('tracking_number', 'RESI-SAMA')->count());

        $this->expectException(UniqueConstraintViolationException::class);
        $this->product('SKU-SAMA', 'Duplikat di tenant A', 1);
    }

    public function test_tenant_a_only_lists_and_opens_its_own_products(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.products.index'))
            ->assertOk()
            ->assertSee('Barang Milik A')
            ->assertDontSee('Barang Milik B')
            ->assertDontSee('SKU-B-SAJA');

        $this->actingAs($this->adminA)->get(route('admin.products.show', $this->productB->id))->assertNotFound();
        $this->actingAs($this->adminA)->get(route('admin.products.edit', $this->onlyB->id))->assertNotFound();
    }

    public function test_tenant_a_cannot_update_or_delete_tenant_b_products(): void
    {
        $this->actingAs($this->adminA)->put(route('admin.products.update', $this->onlyB->id), [
            'sku' => 'DIBAJAK', 'name' => 'Dibajak', 'unit' => 'pcs', 'min_stock' => 0,
        ])->assertNotFound();

        $this->actingAs($this->adminA)->delete(route('admin.products.destroy', $this->onlyB->id))->assertNotFound();

        $this->assertDatabaseHas('products', ['id' => $this->onlyB->id, 'sku' => 'SKU-B-SAJA', 'name' => 'Rahasia Klien B']);
    }

    public function test_sku_uniqueness_is_checked_per_tenant(): void
    {
        // SKU yang hanya dipakai B boleh dipakai A.
        $this->actingAs($this->adminA)->post(route('admin.products.store'), [
            'sku' => 'SKU-B-SAJA', 'name' => 'Barang Baru A', 'unit' => 'pcs', 'min_stock' => 0,
        ])->assertSessionHasNoErrors();

        // SKU milik A sendiri tetap ditolak.
        $this->actingAs($this->adminA)->post(route('admin.products.store'), [
            'sku' => 'SKU-SAMA', 'name' => 'Dobel', 'unit' => 'pcs', 'min_stock' => 0,
        ])->assertSessionHasErrors('sku');

        $this->assertSame(1, DB::table('products')->where('tenant_id', 1)->where('sku', 'SKU-B-SAJA')->count());
    }

    /* ---------------------------------------------------------- stok --- */

    public function test_tenant_a_cannot_move_stock_of_a_tenant_b_product(): void
    {
        $this->actingAs($this->adminA)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'items' => [['product_id' => $this->onlyB->id, 'quantity' => 100]],
        ])->assertSessionHasErrors('items.0.product_id');

        $this->assertSame(0, Inbound::withoutGlobalScopes()->count());
        $this->assertSame(9, (int) DB::table('products')->where('id', $this->onlyB->id)->value('stock'));
    }

    public function test_stock_report_and_movements_only_show_own_tenant(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.reports.stock'))
            ->assertOk()
            ->assertSee('Barang Milik A')
            ->assertDontSee('Rahasia Klien B');

        $this->actingAs($this->adminA)->get(route('admin.movements.index'))
            ->assertOk()
            ->assertDontSee('SKU-B-SAJA');

        // Laporan berbasis query mentah juga hanya menghitung milik A.
        $this->actingAs($this->adminA);
        $this->assertSame([1], TenantDB::table('stock_movements')->distinct()->pluck('tenant_id')->all());
        $this->assertSame(7, (int) TenantDB::table('products')->where('sku', 'SKU-SAMA')->value('stock'));
        $this->assertTrue(StockMovement::query()->get()->every(fn ($m) => $m->tenant_id === 1));
    }

    public function test_stock_api_token_only_reads_its_own_tenant(): void
    {
        config(['stock_api.enabled' => true, 'stock_api.token' => 'token-lama-a']);
        StockApiAllowedIp::create(['ip_address' => '127.0.0.1', 'label' => 'A', 'is_active' => true]);

        $this->asB(function () {
            StockApiAllowedIp::create(['ip_address' => '127.0.0.1', 'label' => 'B', 'is_active' => true]);
        });
        $this->tenantB->forceFill(['stock_api_token_hash' => hash('sha256', 'token-b')])->save();

        $this->withToken('token-lama-a')->getJson('/api/v1/stocks?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.sku', 'SKU-SAMA')
            ->assertJsonPath('data.0.qty', 7);

        $this->withToken('token-b')->getJson('/api/v1/stocks?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonMissing(['qty' => 7]);
    }

    /* ----------------------------------------------- resi & pesanan --- */

    public function test_tenant_a_orders_page_hides_tenant_b_waybills(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('RESI-SAMA')
            ->assertDontSee('RESI-B-SAJA');
    }

    public function test_scanning_a_tenant_b_waybill_as_tenant_a_finds_nothing(): void
    {
        $this->actingAs($this->adminA)
            ->postJson(route('admin.outbounds.marketplace.store'), ['code' => 'RESI-B-SAJA'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        // Resi yang sama di dua tenant: yang terbuka adalah milik A.
        $response = $this->actingAs($this->adminA)
            ->postJson(route('admin.outbounds.marketplace.store'), ['code' => 'RESI-SAMA'])
            ->assertOk();

        $outbound = DB::table('outbounds')->where('id', $response->json('outbound.id'))->first();
        $orderA = DB::table('shipment_orders')->where('tenant_id', 1)->where('tracking_number', 'RESI-SAMA')->value('id');

        $this->assertSame(1, (int) $outbound->tenant_id);
        $this->assertSame($orderA, $outbound->shipment_order_id);
        $this->assertSame(0, DB::table('outbounds')->where('tenant_id', $this->tenantB->id)->count());
    }

    public function test_tenant_b_mobile_app_sees_only_its_own_orders(): void
    {
        $token = $this->postJson('/api/mobile/login', ['email' => 'admin@klien-b.test', 'password' => 'password'])
            ->assertOk()
            ->json('token');

        $this->withToken($token)->getJson('/api/mobile/orders')
            ->assertOk()
            ->assertSee('RESI-B-SAJA');

        $orderA = DB::table('shipment_orders')->where('tenant_id', 1)->value('id');
        $this->withToken($token)->getJson('/api/mobile/orders/'.$orderA)->assertNotFound();
    }

    /* ------------------------------------------------------- dasar --- */

    public function test_without_a_tenant_nothing_is_read_and_nothing_can_be_written(): void
    {
        $context = app(TenantContext::class);
        $context->setFallback(null);

        $this->assertSame(0, Product::count());
        $this->assertSame(0, ShipmentOrder::count());

        $this->expectException(MissingTenantException::class);
        Product::create(['sku' => 'TANPA-TENANT', 'name' => 'x', 'unit' => 'pcs']);
    }

    public function test_tenant_id_cannot_be_mass_assigned_or_moved(): void
    {
        $product = Product::create(['sku' => 'COBA', 'name' => 'Coba', 'unit' => 'pcs', 'tenant_id' => $this->tenantB->id]);
        $this->assertSame(1, $product->tenant_id);

        $this->expectException(\LogicException::class);
        $product->forceFill(['tenant_id' => $this->tenantB->id])->save();
    }

    public function test_update_by_key_never_touches_another_tenant_row(): void
    {
        // Model berkunci teks (pengaturan) memakai kunci yang sama di dua tenant.
        \App\Models\AppSetting::put('orders.normal_ship_days', '3');
        $this->asB(fn () => \App\Models\AppSetting::put('orders.normal_ship_days', '9'));

        \App\Models\AppSetting::put('orders.normal_ship_days', '4');

        $this->assertSame('4', DB::table('app_settings')->where('tenant_id', 1)->value('value'));
        $this->assertSame('9', DB::table('app_settings')->where('tenant_id', $this->tenantB->id)->value('value'));
        $this->assertSame(4, \App\Models\AppSetting::normalShipDays());
        $this->asB(fn () => $this->assertSame(9, \App\Models\AppSetting::normalShipDays()));
    }

    /* ------------------------------------------------------ helpers --- */

    private function asB(callable $callback): mixed
    {
        return app(TenantContext::class)->run($this->tenantB->id, $callback);
    }

    private function product(string $sku, string $name, int $stock): Product
    {
        $product = Product::create(['sku' => $sku, 'name' => $name, 'unit' => 'pcs', 'min_stock' => 0]);
        $product->forceFill(['stock' => $stock])->save();

        StockMovement::create([
            'product_id' => $product->id, 'type' => 'in', 'quantity' => $stock,
            'balance_after' => $stock, 'note' => 'Saldo awal '.$sku,
        ]);

        return $product;
    }

    private function order(string $tracking, string $orderNumber, Product $product): ShipmentOrder
    {
        $import = ShipmentImport::create(['filename' => 't.csv', 'source' => 'tiktok', 'row_count' => 1, 'detected_columns' => []]);

        $order = $import->orders()->create([
            'tracking_number' => $tracking,
            'order_number' => $orderNumber,
            'marketplace' => 'TikTok Shop',
            'courier' => 'SPX',
            'order_date' => now(),
        ]);

        $order->items()->create([
            'sku' => $product->sku, 'product_id' => $product->id,
            'product_name' => $product->name, 'quantity' => 1,
        ]);

        return $order;
    }
}
