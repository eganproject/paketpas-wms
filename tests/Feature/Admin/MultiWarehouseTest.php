<?php

namespace Tests\Feature\Admin;

use App\Channels\ChannelStockCalculator;
use App\Models\ChannelAccount;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\StockService;
use App\Services\WarehouseAssigner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Multi gudang: stok per gudang, pindah stok, gudang pengirim pesanan, dan
 * sumber stok per toko. Lihat docs/MULTI-GUDANG.md.
 */
class MultiWarehouseTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    protected User $admin;

    protected Product $item;

    protected Warehouse $main;

    protected Warehouse $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->main = Warehouse::default();
        $this->branch = Warehouse::create(['code' => 'SBY', 'name' => 'Gudang Surabaya']);
        $this->item = Product::create(['sku' => 'KAOS-01', 'name' => 'Kaos Polos', 'unit' => 'pcs', 'min_stock' => 0]);
    }

    public function test_a_tenant_always_has_exactly_one_default_warehouse(): void
    {
        $this->assertTrue($this->main->is_default);
        $this->assertSame(1, Warehouse::where('is_default', true)->count());

        $this->branch->makeDefault();

        $this->assertSame($this->branch->id, Warehouse::defaultId());
        $this->assertSame(1, Warehouse::where('is_default', true)->count());
    }

    public function test_inbound_goes_into_its_own_warehouse_and_total_stays_the_sum(): void
    {
        $this->receive($this->branch, 7);
        $this->receive($this->main, 3);

        $this->assertSame(10, $this->item->refresh()->stock);
        $this->assertSame(7, $this->stockIn($this->branch));
        $this->assertSame(3, $this->stockIn($this->main));

        $movement = StockMovement::where('warehouse_id', $this->branch->id)->sole();
        $this->assertSame(7, $movement->warehouse_balance_after);
        $this->assertSame(7, $movement->balance_after);
    }

    public function test_outbound_cannot_take_stock_that_lives_in_another_warehouse(): void
    {
        $this->receive($this->branch, 5);

        $outbound = $this->outbound($this->main, 2);

        try {
            app(StockService::class)->postOutbound($outbound);
            $this->fail('Stok gudang utama kosong, dokumen tidak boleh diproses.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Gudang Utama', implode(' ', $e->errors()['items']));
        }

        app(StockService::class)->postOutbound($this->outbound($this->branch, 2));

        $this->assertSame(3, $this->stockIn($this->branch));
        $this->assertSame(3, $this->item->refresh()->stock);
    }

    public function test_transfer_moves_stock_between_warehouses_without_changing_the_total(): void
    {
        $this->receive($this->main, 10);

        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->item->id, 'quantity' => 4]],
            'post' => 1,
        ])->assertSessionHas('success');

        $transfer = StockTransfer::sole();
        $this->assertTrue($transfer->isPosted());
        $this->assertSame(6, $this->stockIn($this->main));
        $this->assertSame(4, $this->stockIn($this->branch));
        $this->assertSame(10, $this->item->refresh()->stock);
        $this->assertSame(2, StockMovement::where('reference_type', $transfer->getMorphClass())->count());

        // Diproses dua kali tidak memindahkan stok lagi.
        $this->actingAs($this->admin)->post(route('admin.transfers.post', $transfer))->assertSessionHasErrors('status');
        $this->assertSame(4, $this->stockIn($this->branch));
    }

    public function test_transfer_cannot_move_more_than_the_source_warehouse_holds(): void
    {
        $this->receive($this->main, 2);
        $this->receive($this->branch, 9);

        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->item->id, 'quantity' => 3]],
            'post' => 1,
        ])->assertSessionHasErrors('items');

        $this->assertSame(2, $this->stockIn($this->main));
        $this->assertTrue(StockTransfer::sole()->isDraft());
    }

    public function test_transfer_needs_two_different_warehouses(): void
    {
        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->main->id,
            'items' => [['product_id' => $this->item->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('to_warehouse_id');
    }

    public function test_opname_compares_against_the_counted_warehouse(): void
    {
        $this->receive($this->main, 8);
        $this->receive($this->branch, 3);

        $this->actingAs($this->admin)->post(route('admin.opnames.store'), [
            'date' => now()->toDateString(),
            'scope' => 'all',
            'warehouse_id' => $this->branch->id,
        ]);

        $opname = StockOpname::sole();
        $this->assertSame($this->branch->id, $opname->warehouse_id);
        $this->assertSame(3, $opname->items()->where('product_id', $this->item->id)->value('system_quantity'));
    }

    public function test_stock_written_outside_the_stock_service_belongs_to_the_default_warehouse(): void
    {
        // Data lama / tes lama: saldo ditulis langsung ke products.
        $this->item->forceFill(['stock' => 5])->save();

        $this->assertSame(5, $this->stockIn($this->main));
        $this->assertSame(0, $this->stockIn($this->branch));

        app(StockService::class)->postOutbound($this->outbound($this->main, 2));

        $this->assertSame(3, $this->item->refresh()->stock);
        $this->assertSame(3, (int) WarehouseStock::where('warehouse_id', $this->main->id)->value('stock'));
    }

    public function test_store_stock_follows_its_source_warehouse(): void
    {
        $this->receive($this->main, 6);
        $this->receive($this->branch, 4);

        $all = $this->account('SHOP-ALL');
        $sby = $this->account('SHOP-SBY', ['stock_warehouse_id' => $this->branch->id]);
        $calculator = app(ChannelStockCalculator::class);

        $allListing = $this->listing($all, 'P-1', $this->item);
        $sbyListing = $this->listing($sby, 'P-2', $this->item);

        $this->assertSame(10, $calculator->forListings($all, collect([$allListing]))[$allListing->id]);
        $this->assertSame(4, $calculator->forListings($sby, collect([$sbyListing]))[$sbyListing->id]);
    }

    public function test_orders_ship_from_the_first_warehouse_with_enough_stock_and_can_be_moved(): void
    {
        $this->receive($this->main, 1);
        $this->receive($this->branch, 5);

        $order = ShipmentOrder::create(['tracking_number' => 'SPX-1', 'marketplace' => 'Shopee']);
        $order->items()->create(['sku' => 'KAOS-01', 'product_name' => 'Kaos', 'quantity' => 3, 'product_id' => $this->item->id]);

        $this->assertSame($this->branch->id, app(WarehouseAssigner::class)->pick($order));

        $small = ShipmentOrder::create(['tracking_number' => 'SPX-2', 'marketplace' => 'Shopee']);
        $small->items()->create(['sku' => 'KAOS-01', 'product_name' => 'Kaos', 'quantity' => 1, 'product_id' => $this->item->id]);
        $this->assertSame($this->main->id, app(WarehouseAssigner::class)->pick($small));

        // Manual: pindah ke gudang lain.
        $this->actingAs($this->admin)
            ->put(route('admin.orders.warehouse', $small), ['warehouse_id' => $this->branch->id])
            ->assertSessionHas('success');
        $this->assertSame($this->branch->id, $small->refresh()->warehouse_id);
    }

    public function test_client_can_turn_off_automatic_warehouse_choice(): void
    {
        $this->receive($this->main, 1);
        $this->receive($this->branch, 5);

        app(\App\Modules\ModuleSettings::class)->put(new \App\Modules\Definitions\Warehouses, ['warehouses.auto_assign' => false], $this->admin);

        $order = ShipmentOrder::create(['tracking_number' => 'SPX-9', 'marketplace' => 'Shopee']);
        $order->items()->create(['sku' => 'KAOS-01', 'product_name' => 'Kaos', 'quantity' => 3, 'product_id' => $this->item->id]);

        $this->assertSame($this->main->id, app(WarehouseAssigner::class)->pick($order));
    }

    public function test_rework_and_qc_damage_stay_in_their_own_warehouse(): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT,
            'warehouse_id' => $this->branch->id,
        ]);
        $inbound->items()->create(['product_id' => $this->item->id, 'quantity' => 5, 'damaged_quantity' => 2]);
        $this->actingAs($this->admin);
        app(StockService::class)->postInbound($inbound);

        // Rakit ulang: bahan karantina gudang cabang, hasilnya masuk gudang cabang juga.
        $this->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => \App\Models\DamagedDisposal::ACTION_REWORK,
            'warehouse_id' => $this->branch->id,
            'quantities' => [$this->item->id => 2],
            'outputs' => [$this->item->id => 1],
            'process' => true,
        ])->assertRedirect();

        $branch = WarehouseStock::breakdown([$this->item->id])[$this->item->id];
        $this->assertSame(4, (int) $branch[$this->branch->id]['stock']);
        $this->assertSame(0, (int) $branch[$this->branch->id]['damaged_stock']);
        $this->assertSame(0, (int) ($branch[$this->main->id]['stock'] ?? 0));

        // Stok yang ada di gudang lain tidak bisa dikeluarkan dari gudang utama.
        $this->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => \App\Models\DamagedDisposal::ACTION_WRITE_OFF,
            'bucket' => 'good',
            'warehouse_id' => $this->main->id,
            'quantities' => [$this->item->id => 1],
        ])->assertSessionHasErrors('quantities');

        // Tombol Rusak di QC: unit rusak diambil dari gudang paketnya.
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_MARKETPLACE,
            'marketplace' => 'Shopee', 'recipient' => 'Pembeli', 'tracking_number' => 'SPXWH1',
            'status' => Outbound::STATUS_DRAFT, 'resi_verified_at' => now(), 'warehouse_id' => $this->branch->id,
        ]);
        $line = $outbound->items()->create(['product_id' => $this->item->id, 'quantity' => 1]);

        $this->postJson(route('admin.outbounds.scan.damaged', $outbound), ['outbound_item_id' => $line->id])
            ->assertOk()
            ->assertJsonPath('item.stock', 3);

        $this->assertSame($this->branch->id, (int) \App\Models\DamagedDisposal::latest('id')->value('warehouse_id'));
        $branch = WarehouseStock::breakdown([$this->item->id])[$this->item->id];
        $this->assertSame(3, (int) $branch[$this->branch->id]['stock']);
        $this->assertSame(1, (int) $branch[$this->branch->id]['damaged_stock']);
    }

    public function test_a_shipped_order_cannot_change_warehouse(): void
    {
        $this->receive($this->main, 3);
        $order = ShipmentOrder::create(['tracking_number' => 'SPX-9', 'marketplace' => 'Shopee']);
        $outbound = $this->outbound($this->main, 1);
        $outbound->forceFill(['shipment_order_id' => $order->id])->save();
        app(StockService::class)->postOutbound($outbound);

        $this->actingAs($this->admin)
            ->put(route('admin.orders.warehouse', $order), ['warehouse_id' => $this->branch->id])
            ->assertSessionHasErrors('warehouse_id');
    }

    public function test_warehouse_pages_render_and_warehouses_can_be_managed(): void
    {
        $this->receive($this->branch, 2);
        $transfer = StockTransfer::create([
            'code' => StockTransfer::nextCode(), 'date' => now(), 'status' => StockTransfer::STATUS_DRAFT,
            'from_warehouse_id' => $this->branch->id, 'to_warehouse_id' => $this->main->id,
        ]);
        $transfer->items()->create(['product_id' => $this->item->id, 'quantity' => 1]);

        foreach ([
            route('admin.warehouses.index'),
            route('admin.warehouses.show', $this->branch),
            route('admin.transfers.index'),
            route('admin.transfers.create'),
            route('admin.transfers.show', $transfer),
            route('admin.transfers.edit', $transfer),
            route('admin.products.show', $this->item),
            route('admin.movements.index'),
        ] as $page) {
            $this->actingAs($this->admin)->get($page)->assertOk();
        }

        $this->actingAs($this->admin)->post(route('admin.warehouses.store'), ['code' => 'jkt', 'name' => 'Gudang Jakarta'])
            ->assertSessionHas('success');
        $this->assertSame('JKT', Warehouse::where('name', 'Gudang Jakarta')->value('code'));

        $this->actingAs($this->admin)->put(route('admin.warehouses.update', $this->main), ['code' => 'UTAMA', 'name' => 'Gudang Utama', 'is_active' => false])
            ->assertSessionHas('error');
        $this->assertTrue($this->main->refresh()->is_active);
    }

    public function test_inactive_warehouses_cannot_receive_new_documents(): void
    {
        $this->branch->update(['is_active' => false]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->item->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('warehouse_id');
    }

    public function test_with_the_module_closed_everything_uses_the_default_warehouse(): void
    {
        \App\Models\Tenant::findOrFail(1)->forceFill(['module_overrides' => ['multi_warehouse' => false]])->save();

        $this->actingAs($this->admin)->get(route('admin.warehouses.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.transfers.index'))->assertForbidden();

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->item->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('warehouse_id');

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'items' => [['product_id' => $this->item->id, 'quantity' => 1]],
        ]);
        $this->assertSame($this->main->id, Inbound::sole()->warehouse_id);
    }

    /* ------------------------------------------------------------------ */

    private function receive(Warehouse $warehouse, int $quantity): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT,
            'warehouse_id' => $warehouse->id,
        ]);
        $inbound->items()->create(['product_id' => $this->item->id, 'quantity' => $quantity]);
        $this->actingAs($this->admin);
        app(StockService::class)->postInbound($inbound);
    }

    private function outbound(Warehouse $warehouse, int $quantity): Outbound
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Pembeli', 'status' => Outbound::STATUS_DRAFT, 'warehouse_id' => $warehouse->id,
        ]);
        $outbound->items()->create(['product_id' => $this->item->id, 'quantity' => $quantity]);

        return $outbound->load('items.product');
    }

    private function stockIn(Warehouse $warehouse): int
    {
        return WarehouseStock::goodIn($warehouse->id, [$this->item->id])[$this->item->id] ?? 0;
    }
}
