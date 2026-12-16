<?php

namespace Tests\Feature\Frontend;

use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\OutboundBundle;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\Role;
use App\Models\ShipmentImport;
use App\Models\ShipmentOrder;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Barang Masuk, Penjualan Manual, stasiun scan, dan
 * Pemasok di tampilan Next.js (frontend/src/app/{inbounds,outbounds,suppliers}).
 */
class InboundsOutboundsSuppliersPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $product;

    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->product = Product::create([
            'sku' => 'FLT-OLI', 'barcode' => '8991234500035',
            'name' => 'Filter Oli', 'unit' => 'pcs', 'min_stock' => 0,
        ]);
        $this->supplier = Supplier::create([
            'code' => Supplier::nextCode(), 'name' => 'PT Sumber Otoparts', 'is_active' => true,
        ]);
    }

    protected function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    protected function inbound(array $attributes = [], int $quantity = 5, int $damaged = 0): Inbound
    {
        $inbound = Inbound::create($attributes + [
            'code' => Inbound::nextCode(),
            'date' => now(),
            'supplier_id' => $this->supplier->id,
            'status' => Inbound::STATUS_DRAFT,
            'user_id' => $this->admin->id,
        ]);
        $inbound->items()->create([
            'product_id' => $this->product->id, 'quantity' => $quantity, 'damaged_quantity' => $damaged,
        ]);

        return $inbound;
    }

    protected function package(string $tracking, int $quantity, int $scanned, bool $verified = true): Outbound
    {
        $import = ShipmentImport::first() ?? ShipmentImport::create([
            'filename' => 'ginee.xlsx', 'user_id' => $this->admin->id,
        ]);
        $order = ShipmentOrder::create([
            'shipment_import_id' => $import->id, 'tracking_number' => $tracking,
            'order_number' => 'ORD-'.$tracking, 'marketplace' => 'Shopee',
        ]);

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(),
            'date' => now(),
            'type' => Outbound::TYPE_MARKETPLACE,
            'shipment_order_id' => $order->id,
            'recipient' => 'Pembeli marketplace',
            'tracking_number' => $tracking,
            'status' => Outbound::STATUS_DRAFT,
            'resi_verified_at' => $verified ? now() : null,
            'user_id' => $this->admin->id,
        ]);
        $outbound->items()->create([
            'product_id' => $this->product->id, 'quantity' => $quantity, 'scanned_quantity' => $scanned,
        ]);

        return $outbound;
    }

    protected function manual(string $recipient = 'Toko Maju', int $quantity = 2): Outbound
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(),
            'date' => now(),
            'type' => Outbound::TYPE_REGULAR,
            'recipient' => $recipient,
            'status' => Outbound::STATUS_DRAFT,
            'sale_amount' => 50000,
            'user_id' => $this->admin->id,
        ]);
        $outbound->items()->create(['product_id' => $this->product->id, 'quantity' => $quantity]);

        return $outbound;
    }

    /* ------------------------------------------------------ barang masuk -- */

    public function test_inbound_index_sends_rows_and_status_counts(): void
    {
        $this->inbound(quantity: 4);
        $this->inbound(['status' => Inbound::STATUS_PENDING], quantity: 6);

        $response = $this->next(route('admin.inbounds.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.inbounds.index')
            ->assertJsonStructure(['data' => [
                'inbounds' => ['data' => [['id', 'code', 'date', 'reference', 'status', 'supplier' => ['name'],
                    'items_count', 'items_sum_quantity', 'status_label', 'status_variant', 'is_editable', 'total_quantity']], 'meta'],
                'status_counts',
            ]]);

        $this->assertSame(['draft' => 1, 'pending' => 1], $response->json('data.status_counts'));
        $rows = collect($response->json('data.inbounds.data'))->keyBy('status');
        $this->assertSame(4, $rows['draft']['total_quantity']);
        $this->assertTrue($rows['draft']['is_editable']);
        $this->assertFalse($rows['pending']['is_editable']);
        $this->assertSame('Menunggu persetujuan', $rows['pending']['status_label']);
    }

    public function test_inbound_show_sends_items_supplier_and_approval_people(): void
    {
        $inbound = $this->inbound(['reference' => 'SJ-1'], quantity: 5, damaged: 2);

        $this->next(route('admin.inbounds.show', $inbound))
            ->assertOk()
            ->assertJsonPath('view', 'admin.inbounds.show')
            ->assertJsonPath('data.inbound.supplier.name', 'PT Sumber Otoparts')
            ->assertJsonPath('data.inbound.user.name', $this->admin->name)
            ->assertJsonPath('data.inbound.submitter', null)
            ->assertJsonPath('data.inbound.total_quantity', 5)
            ->assertJsonPath('data.inbound.damaged_quantity', 2)
            ->assertJsonPath('data.inbound.items.0.product.sku', 'FLT-OLI')
            ->assertJsonPath('data.inbound.items.0.good_quantity', 3);
    }

    public function test_inbound_form_sends_catalog_suppliers_and_open_returns(): void
    {
        $this->next(route('admin.inbounds.create'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.inbounds.create')
            ->assertJsonStructure(['data' => ['code', 'products' => [['id', 'sku', 'name', 'unit', 'available_stock']], 'suppliers' => [['id', 'code', 'name']], 'openReturns']]);

        $inbound = $this->inbound();
        $this->next(route('admin.inbounds.edit', $inbound))
            ->assertOk()
            ->assertJsonPath('data.inbound.items.0.quantity', 5);

        // Dokumen yang tidak bisa diubah dialihkan ke detail dengan pesan.
        $inbound->forceFill(['status' => Inbound::STATUS_PENDING])->save();
        $this->next(route('admin.inbounds.edit', $inbound))
            ->assertOk()
            ->assertJsonPath('redirect', '/admin/inbounds/'.$inbound->id)
            ->assertJsonPath('flash.error', fn ($message) => filled($message));
    }

    public function test_inbound_store_answers_with_redirect_and_validation_errors(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.inbounds.store'), ['date' => '', 'items' => []], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'items']);

        $response = $this->actingAs($this->admin)->postJson(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'damaged_quantity' => 0, 'note' => '']],
        ], ['X-Paketpas-Client' => 'next'])->assertOk();

        $this->assertStringStartsWith('/admin/inbounds/', $response->json('redirect'));
        $this->assertStringContainsString('berhasil disimpan', $response->json('flash.success'));
    }

    /* ---------------------------------------------------- barang keluar -- */

    public function test_outbound_index_sends_stages_and_counts(): void
    {
        $this->manual('Toko Maju', 3);
        $this->package('SPXID1', 1, 0);

        $response = $this->next(route('admin.outbounds.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.outbounds.index')
            ->assertJsonPath('data.stages.draft.label', 'Draft')
            ->assertJsonPath('data.stage_counts.draft', 1)
            ->assertJsonPath('data.outbounds.meta.total', 1);

        $row = $response->json('data.outbounds.data.0');
        $this->assertSame('Toko Maju', $row['recipient']);
        $this->assertSame('draft', $row['stage']);
        $this->assertSame('Draft', $row['stage_label']);
        $this->assertSame(3, $row['total_quantity']);
        $this->assertTrue($row['is_editable']);
    }

    public function test_outbound_show_sends_blockers_marketplace_and_bundles(): void
    {
        $package = $this->package('SPXID2', 2, 1);

        $this->next(route('admin.outbounds.show', $package))
            ->assertOk()
            ->assertJsonPath('data.outbound.marketplace', 'Shopee')
            ->assertJsonPath('data.outbound.is_marketplace', true)
            ->assertJsonPath('data.outbound.stage', Outbound::STAGE_SCANNING)
            ->assertJsonPath('data.outbound.total_scanned', 1)
            ->assertJsonPath('data.outbound.is_ready_to_post', false)
            ->assertJsonPath('data.outbound.posting_blockers.0', 'Masih ada barang yang belum selesai discan.')
            ->assertJsonPath('data.outbound.shipment_order.order_number', 'ORD-SPXID2')
            ->assertJsonPath('data.outbound.items.0.remaining_to_scan', 1)
            ->assertJsonPath('data.outbound.submitter', null);

        $manual = $this->manual();
        $this->next(route('admin.outbounds.show', $manual))
            ->assertOk()
            ->assertJsonPath('data.outbound.is_ready_to_post', true)
            ->assertJsonPath('data.outbound.sale_amount', fn ($value) => (float) $value === 50000.0);
    }

    public function test_outbound_edit_sends_loose_items_apart_from_bundles(): void
    {
        $bundle = Product::create(['sku' => 'PAKET', 'name' => 'Paket Servis', 'unit' => 'set', 'min_stock' => 0, 'type' => Product::TYPE_BUNDLE]);
        ProductBundleItem::create(['bundle_id' => $bundle->id, 'component_id' => $this->product->id, 'quantity' => 2]);

        $outbound = $this->manual('Toko Maju', 5);
        OutboundBundle::create([
            'outbound_id' => $outbound->id, 'bundle_id' => $bundle->id, 'quantity' => 1,
            'composition' => [['product_id' => $this->product->id, 'sku' => 'FLT-OLI', 'name' => 'Filter Oli', 'quantity' => 2]],
        ]);

        $response = $this->next(route('admin.outbounds.edit', $outbound))
            ->assertOk()
            ->assertJsonPath('view', 'admin.outbounds.edit')
            ->assertJsonPath('data.loose_items.0.quantity', 3)
            ->assertJsonPath('data.outbound.bundles.0.bundle_id', $bundle->id)
            ->assertJsonPath('data.defaultType', Outbound::TYPE_REGULAR);

        $catalog = collect($response->json('data.products'))->keyBy('sku');
        $this->assertTrue($catalog['PAKET']['is_bundle']);
        $this->assertCount(1, $catalog['PAKET']['bundle_components']);
    }

    public function test_scan_page_sends_progress_and_order(): void
    {
        $package = $this->package('SPXID3', 2, 0, verified: false);

        // Paket dari data pesanan dibuka di QC Kemas pada resinya.
        $this->next(route('admin.outbounds.scan', $package))
            ->assertOk()
            ->assertJsonPath('redirect', '/admin/outbounds/marketplace?outbound='.$package->id);

        // Dokumen marketplace buatan tangan (tanpa data pesanan) tetap punya panel scan.
        $handmade = $this->package('SPXID4', 2, 0, verified: false);
        $handmade->forceFill(['shipment_order_id' => null])->save();

        $this->next(route('admin.outbounds.scan', $handmade))
            ->assertOk()
            ->assertJsonPath('view', 'admin.outbounds.scan')
            ->assertJsonPath('data.progress.resi_verified', false)
            ->assertJsonPath('data.progress.total', 2);

        // Endpoint scan tetap menjawab JSON apa adanya.
        $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.scan.resi', $package), ['code' => 'SPXID3'], ['X-Paketpas-Client' => 'next'])
            ->assertOk()
            ->assertJsonPath('progress.resi_verified', true);

        $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.scan.item', $package), ['code' => 'TIDAK-ADA'], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['code']]);

        // Dokumen reguler tidak punya panel scan.
        $this->next(route('admin.outbounds.scan', $this->manual()))
            ->assertOk()
            ->assertJsonPath('flash.error', fn ($message) => filled($message));
    }

    public function test_handover_and_packing_station_pages(): void
    {
        $ready = $this->package('SPXID4', 2, 2);
        $this->package('SPXID5', 3, 1);

        $this->next(route('admin.outbounds.handover'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.outbounds.handover')
            ->assertJsonPath('data.handoverCount', 1)
            ->assertJsonPath('data.outbounds.data.0.id', $ready->id)
            ->assertJsonPath('data.outbounds.data.0.marketplace', 'Shopee')
            ->assertJsonPath('data.outbounds.data.0.is_order_cancelled', false)
            ->assertJsonPath('data.outbounds.data.0.items_count', 1)
            ->assertJsonPath('data.outbounds.data.0.items_sum_quantity', 2)
            ->assertJsonPath('data.marketplaces', ['Shopee']);

        $this->next(route('admin.outbounds.marketplace'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.outbounds.marketplace')
            ->assertJsonPath('data.handoverCount', 1)
            ->assertJsonPath('data.pending.0.tracking_number', 'SPXID5')
            ->assertJsonPath('data.pending.0.is_resi_verified', true);
    }

    /* ---------------------------------------------------------- pemasok -- */

    public function test_supplier_pages_send_rows_history_and_summary(): void
    {
        $this->inbound(quantity: 7);

        $this->next(route('admin.suppliers.index'))
            ->assertOk()
            ->assertJsonPath('data.suppliers.data.0.name', 'PT Sumber Otoparts')
            ->assertJsonPath('data.suppliers.data.0.inbounds_count', 1);

        $this->next(route('admin.suppliers.show', $this->supplier))
            ->assertOk()
            ->assertJsonPath('view', 'admin.suppliers.show')
            ->assertJsonPath('data.supplier.name', 'PT Sumber Otoparts')
            ->assertJsonPath('data.inbounds.data.0.total_quantity', 7)
            ->assertJsonPath('data.inbounds.data.0.status_label', 'Draft')
            ->assertJsonStructure(['data' => ['returnSummary']]);

        $this->next(route('admin.suppliers.edit', $this->supplier))
            ->assertOk()
            ->assertJsonPath('data.code', $this->supplier->code);

        $this->actingAs($this->admin)
            ->putJson(route('admin.suppliers.update', $this->supplier), ['name' => ''], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    /* ------------------------------------------------ hak akses, tenant -- */

    public function test_permissions_are_enforced_on_json_requests(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $inbound = $this->inbound();

        $this->next(route('admin.suppliers.edit', $this->supplier), $staff)->assertForbidden();
        $this->next(route('admin.inbounds.index'), $staff)->assertOk();
        $this->actingAs($staff)
            ->postJson(route('admin.inbounds.approve', $inbound), [], ['X-Paketpas-Client' => 'next'])
            ->assertForbidden();
    }

    public function test_documents_stay_with_their_tenant(): void
    {
        $this->inbound(['reference' => 'MILIK-A']);

        $tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        $adminB = app(TenantContext::class)->run($tenantB->id, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);
            Supplier::create(['code' => 'SUP-B', 'name' => 'Pemasok Rahasia B', 'is_active' => true]);

            return User::factory()->create(['email' => 'b@klien-b.test', 'role_id' => $role->id]);
        });

        $json = json_encode($this->next(route('admin.suppliers.index'), $adminB)->json());
        $this->assertStringContainsString('Pemasok Rahasia B', $json);
        $this->assertStringNotContainsString('PT Sumber Otoparts', $json);

        $json = json_encode($this->next(route('admin.inbounds.index'), $adminB)->json());
        $this->assertStringNotContainsString('MILIK-A', $json);
    }

    public function test_blade_pages_still_render(): void
    {
        $this->actingAs($this->admin);

        $this->get(route('admin.inbounds.index'))->assertOk()->assertDontSee('status_counts');
        $this->get(route('admin.inbounds.show', $this->inbound()))->assertOk();
        $this->get(route('admin.outbounds.index'))->assertOk();
        $this->get(route('admin.outbounds.show', $this->package('SPXID6', 1, 0)))->assertOk();
        $this->get(route('admin.outbounds.edit', $this->manual()))->assertOk();
        $this->get(route('admin.suppliers.show', $this->supplier))->assertOk();
    }
}
