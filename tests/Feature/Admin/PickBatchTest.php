<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\PickBatch;
use App\Models\PickBatchItem;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\Role;
use App\Models\ShipmentOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Services\StockService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Picking gelombang: buat dari resi siap kemas, daftar ambil per rak urut
 * jalur, scan ambil di HP, sortir ke slot, lalu QC Kemas.
 * Lihat docs/PICKING-GELOMBANG.md.
 */
class PickBatchTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Warehouse $main;

    protected Product $kaos;

    protected Product $topi;

    protected WarehouseLocation $a1;

    protected WarehouseLocation $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->actingAs($this->admin);

        $this->main = Warehouse::default();
        $this->kaos = Product::create(['sku' => 'KAOS-01', 'name' => 'Kaos Polos', 'unit' => 'pcs', 'min_stock' => 0, 'barcode' => '899000001']);
        $this->topi = Product::create(['sku' => 'TOPI-01', 'name' => 'Topi', 'unit' => 'pcs', 'min_stock' => 0]);
        // B-02 lebih dulu di jalur ambil daripada A-01.
        $this->a1 = WarehouseLocation::create(['warehouse_id' => $this->main->id, 'code' => 'A-01', 'pick_sequence' => 2]);
        $this->b2 = WarehouseLocation::create(['warehouse_id' => $this->main->id, 'code' => 'B-02', 'pick_sequence' => 1]);

        $this->receive($this->kaos, 10, $this->a1);
        $this->receive($this->topi, 10, $this->b2);
    }

    public function test_batch_groups_orders_into_a_pick_list_by_rack_route_with_slots_by_urgency(): void
    {
        $paket = Product::create(['sku' => 'PAKET', 'name' => 'Paket', 'unit' => 'pcs', 'min_stock' => 0, 'type' => Product::TYPE_BUNDLE]);
        ProductBundleItem::create(['bundle_id' => $paket->id, 'component_id' => $this->kaos->id, 'quantity' => 2]);

        $late = $this->order('R-LATE', [[$this->kaos, 1]], ['ship_by' => now()->addDays(3)]);
        $urgent = $this->order('R-URGENT', [[$paket, 1], [$this->topi, 1]], ['ship_by' => now()->addHour()]);

        $batch = $this->createBatch([$late, $urgent]);

        $this->assertSame(PickBatch::STATUS_PICKING, $batch->status);
        $this->assertStringStartsWith('PG-', $batch->code);
        $this->assertSame(
            [$urgent->id => 1, $late->id => 2],
            $batch->orders()->orderBy('slot')->pluck('slot', 'shipment_order_id')->all(),
        );

        // Topi di B-02 (jalur 1) lebih dulu, lalu kaos 3 pcs (paket dipecah) di A-01.
        $items = $batch->items()->orderBy('sequence')->get();
        $this->assertSame(['B-02', 'A-01'], $items->pluck('location_code')->all());
        $this->assertSame([1, 3], $items->pluck('quantity')->all());

        // Resi yang sedang di gelombang tidak bisa masuk gelombang lain.
        $this->post(route('admin.pick-batches.store'), ['warehouse_id' => $this->main->id, 'orders' => [$late->id]])
            ->assertSessionHasErrors('orders');
    }

    public function test_orders_already_being_packed_or_waiting_for_stock_are_not_candidates(): void
    {
        $ready = $this->order('R1', [[$this->kaos, 1]]);
        $short = $this->order('R2', [[$this->kaos, 50]]);
        $packing = $this->order('R3', [[$this->topi, 1]]);
        Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_MARKETPLACE, 'recipient' => 'B',
            'tracking_number' => 'R3', 'status' => Outbound::STATUS_DRAFT, 'shipment_order_id' => $packing->id, 'resi_verified_at' => now(),
        ]);

        $ids = collect($this->get(route('admin.pick-batches.create'))->assertOk()->viewData('orders'))->pluck('id')->all();

        $this->assertSame([$ready->id], $ids);
        $this->assertNotContains($short->id, $ids);
    }

    public function test_picking_by_scan_follows_the_route_and_rejects_over_picking(): void
    {
        $batch = $this->createBatch([$this->order('R1', [[$this->kaos, 2], [$this->topi, 1]])]);
        $scan = fn (string $code, array $extra = []) => $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => $code] + $extra);

        $scan('b-02')->assertOk()->assertJsonPath('type', 'location')->assertJsonPath('location.code', 'B-02');
        $scan('TOPI-01')->assertOk()->assertJsonPath('completed', true);
        $scan('TOPI-01')->assertStatus(422)->assertJsonValidationErrors('code');
        $scan('899000001', ['quantity' => 3])->assertStatus(422);
        $scan('899000001')->assertOk()->assertJsonPath('state.progress.picked', 2);
        $scan('TIDAK-ADA')->assertStatus(422);

        $scan('KAOS-01')->assertOk()->assertJsonPath('batch_picked', true);
        $this->assertSame(PickBatch::STATUS_SORTING, $batch->refresh()->status);
        $this->assertSame($this->admin->id, $batch->picker_id);

        // Stok tidak bergerak saat picking.
        $this->assertSame(10, $this->kaos->refresh()->stock);
    }

    public function test_location_scan_can_be_required_before_the_item(): void
    {
        AppSetting::put('picking.require_location_scan', '1');
        $batch = $this->createBatch([$this->order('R1', [[$this->kaos, 1]])]);
        $route = route('admin.pick-batches.pick.scan', $batch);

        $this->postJson($route, ['code' => 'KAOS-01'])->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'Scan label lokasi rak dulu · KAOS-01 ada di A-01');
        $this->postJson($route, ['code' => 'KAOS-01', 'location_id' => $this->b2->id])->assertStatus(422);
        $this->postJson($route, ['code' => 'KAOS-01', 'location_id' => $this->a1->id])->assertOk();
    }

    public function test_short_items_and_sorting_assign_the_most_urgent_slot_first(): void
    {
        $first = $this->order('R1', [[$this->kaos, 1]], ['ship_by' => now()->addHour()]);
        $second = $this->order('R2', [[$this->kaos, 1], [$this->topi, 1]], ['ship_by' => now()->addDay()]);
        $batch = $this->createBatch([$first, $second]);

        $kaos = $batch->items()->where('product_id', $this->kaos->id)->sole();
        $topi = $batch->items()->where('product_id', $this->topi->id)->sole();

        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01', 'quantity' => 2])->assertOk();
        // Topi ternyata tidak ada di rak.
        $this->postJson(route('admin.pick-batches.pick.short', [$batch, $topi]), ['quantity' => 1])->assertOk()
            ->assertJsonPath('state.batch.status', PickBatch::STATUS_SORTING);

        $sort = fn (string $code) => $this->postJson(route('admin.pick-batches.sort.scan', $batch), ['code' => $code]);

        $sort('KAOS-01')->assertOk()->assertJsonPath('slot', 1)->assertJsonPath('order_complete', true);
        $sort('KAOS-01')->assertOk()->assertJsonPath('slot', 2)->assertJsonPath('order_complete', false);
        $sort('KAOS-01')->assertStatus(422);

        $this->post(route('admin.pick-batches.finish', $batch))->assertRedirect(route('admin.pick-batches.show', $batch));
        $this->assertSame(PickBatch::STATUS_DONE, $batch->refresh()->status);
        // Semua kaos yang diambil sudah masuk slot: tidak ada sisa.
        $this->assertSame([], $this->get(route('admin.pick-batches.show', $batch))->viewData('leftovers')->all());

        // R2 belum lengkap: kembali bisa masuk gelombang lain; R1 menunggu QC Kemas.
        $ids = collect($this->get(route('admin.pick-batches.create'))->viewData('orders'))->pluck('id')->all();
        $this->assertSame([$second->id], $ids);
    }

    public function test_cancelled_order_is_skipped_while_sorting_and_its_goods_are_leftovers(): void
    {
        $kept = $this->order('R1', [[$this->kaos, 1]], ['ship_by' => now()->addDay()]);
        $gone = $this->order('R2', [[$this->kaos, 1]], ['ship_by' => now()->addHour()]);
        $batch = $this->createBatch([$kept, $gone]);

        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01', 'quantity' => 2])->assertOk();
        $gone->forceFill(['cancelled_at' => now()])->save();

        $this->postJson(route('admin.pick-batches.sort.scan', $batch), ['code' => 'KAOS-01'])
            ->assertOk()->assertJsonPath('slot', 2);
        $response = $this->postJson(route('admin.pick-batches.sort.scan', $batch), ['code' => 'KAOS-01'])->assertStatus(422);
        $this->assertStringContainsString('dibatalkan', $response->json('errors.code.0'));

        $show = $this->get(route('admin.pick-batches.show', $batch))->assertOk();
        $this->assertSame([['product_id' => $this->kaos->id, 'quantity' => 1]], collect($show->viewData('leftovers'))->map(fn ($r) => ['product_id' => $r['product_id'], 'quantity' => $r['quantity']])->all());
        $this->assertSame(1, $show->viewData('progress')['orders_cancelled']);
    }

    public function test_batch_finishes_itself_when_every_order_is_sorted(): void
    {
        $batch = $this->createBatch([$this->order('R1', [[$this->kaos, 1]])]);
        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01'])->assertOk();

        $this->postJson(route('admin.pick-batches.sort.scan', $batch), ['code' => 'KAOS-01'])
            ->assertOk()->assertJsonPath('batch_done', true);
        $this->assertSame(PickBatch::STATUS_DONE, $batch->refresh()->status);
    }

    public function test_qc_kemas_shows_the_slot_and_can_trust_the_sorted_items(): void
    {
        $order = $this->order('R1', [[$this->kaos, 2]]);
        $batch = $this->createBatch([$order]);
        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01', 'quantity' => 2])->assertOk();
        $this->postJson(route('admin.pick-batches.sort.scan', $batch), ['code' => 'KAOS-01', 'quantity' => 2])->assertOk();

        // Bawaan: packer tetap scan ulang barangnya.
        $this->postJson(route('admin.outbounds.marketplace.store'), ['code' => 'R1'])->assertOk()
            ->assertJsonPath('pick_batch.slot', 1)
            ->assertJsonPath('pick_batch.code', $batch->code)
            ->assertJsonPath('progress.scanned', 0);

        Outbound::query()->delete();
        AppSetting::put('picking.sorted_counts_as_scanned', '1');

        $this->postJson(route('admin.outbounds.marketplace.store'), ['code' => 'R1'])->assertOk()
            ->assertJsonPath('progress.scanned', 2)
            ->assertJsonPath('progress.ready', true);
    }

    public function test_cancel_releases_the_orders(): void
    {
        $order = $this->order('R1', [[$this->kaos, 1]]);
        $batch = $this->createBatch([$order]);

        $this->post(route('admin.pick-batches.cancel', $batch))->assertSessionHas('success');
        $this->assertSame(PickBatch::STATUS_CANCELLED, $batch->refresh()->status);
        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01'])->assertStatus(422);

        $this->assertSame([$order->id], collect($this->get(route('admin.pick-batches.create'))->viewData('orders'))->pluck('id')->all());
    }

    public function test_reset_item_and_finish_picking_marks_the_rest_short(): void
    {
        $batch = $this->createBatch([$this->order('R1', [[$this->kaos, 3]])]);
        $item = $batch->items()->sole();

        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01'])->assertOk();
        $this->postJson(route('admin.pick-batches.pick.reset', [$batch, $item]))->assertOk()->assertJsonPath('state.progress.picked', 0);
        $this->postJson(route('admin.pick-batches.pick.scan', $batch), ['code' => 'KAOS-01'])->assertOk();

        $this->post(route('admin.pick-batches.pick.finish', $batch))->assertRedirect(route('admin.pick-batches.sort', $batch));
        $this->assertSame([1, 2], [$item->refresh()->picked_quantity, $item->short_quantity]);
        $this->assertSame(PickBatch::STATUS_SORTING, $batch->refresh()->status);
    }

    public function test_without_bin_locations_the_master_text_location_is_used(): void
    {
        Tenant::findOrFail(1)->forceFill(['module_overrides' => ['bin_locations' => false]])->save();
        $this->kaos->forceFill(['location' => 'rak 9'])->save();

        $batch = $this->createBatch([$this->order('R1', [[$this->kaos, 1], [$this->topi, 1]])]);

        $this->assertSame(['RAK 9', null], $batch->items()->orderBy('sequence')->pluck('location_code')->all());
    }

    public function test_module_switch_and_permissions_guard_the_pages(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $this->actingAs($staff)->get(route('admin.pick-batches.index'))->assertOk();

        $viewer = User::factory()->create(['role_id' => null]);
        $this->actingAs($viewer)->get(route('admin.pick-batches.index'))->assertForbidden();

        Tenant::findOrFail(1)->forceFill(['module_overrides' => ['batch_picking' => false]])->save();
        $this->actingAs($this->admin)->get(route('admin.pick-batches.index'))->assertForbidden();
    }

    public function test_next_frontend_receives_the_page_data(): void
    {
        $order = $this->order('R1', [[$this->kaos, 1]]);
        $headers = ['X-Paketpas-Client' => 'next', 'Accept' => 'application/json'];

        $this->get(route('admin.pick-batches.create'), $headers)->assertOk()
            ->assertJsonPath('view', 'admin.pick-batches.create')
            ->assertJsonStructure(['data' => ['orders' => [['id', 'tracking_number', 'units', 'summary']], 'max_orders', 'warehouses', 'total']]);

        $batch = $this->createBatch([$order]);

        $this->get(route('admin.pick-batches.index'), $headers)->assertOk()
            ->assertJsonStructure(['data' => ['batches' => ['data' => [['id', 'code', 'status', 'status_label', 'orders_count']]], 'counts', 'ready_orders']]);

        $this->get(route('admin.pick-batches.pick', $batch), $headers)->assertOk()
            ->assertJsonPath('view', 'admin.pick-batches.pick')
            ->assertJsonStructure(['data' => ['batch' => ['code', 'status_label'], 'items' => [['id', 'sku', 'location_code', 'remaining']], 'orders' => [['slot', 'tracking_number', 'lines']], 'progress', 'settings']]);
    }

    public function test_pick_list_shows_lot_suggestion_when_lot_tracking_is_on(): void
    {
        $order = $this->order('R1', [[$this->kaos, 2]]);
        \App\Models\StockLot::create([
            'warehouse_id' => $this->main->id, 'product_id' => $this->kaos->id,
            'lot_code' => 'LOT-A', 'expiry_date' => now()->addMonths(3)->toDateString(),
            'received_at' => now(), 'stock' => 5, 'damaged_stock' => 0,
        ]);
        $batch = $this->createBatch([$order]);
        $headers = ['X-Paketpas-Client' => 'next', 'Accept' => 'application/json'];

        $label = $this->get(route('admin.pick-batches.pick', $batch), $headers)->assertOk()->json('data.items.0.lot_label');
        $this->assertStringContainsString('LOT-A', (string) $label);
        $this->assertStringContainsString('(2)', (string) $label);

        Tenant::findOrFail(1)->forceFill(['module_overrides' => ['lot_tracking' => false]])->save();
        $this->get(route('admin.pick-batches.pick', $batch), $headers)->assertOk()->assertJsonPath('data.items.0.lot_label', null);
    }

    /* -------------------------------------------------------------------- */

    private function createBatch(array $orders): PickBatch
    {
        $this->post(route('admin.pick-batches.store'), [
            'warehouse_id' => $this->main->id,
            'orders' => collect($orders)->pluck('id')->all(),
        ])->assertSessionHasNoErrors();

        return PickBatch::latest('id')->firstOrFail();
    }

    /** @param  list<array{0: Product, 1: int}>  $items */
    private function order(string $resi, array $items, array $attributes = []): ShipmentOrder
    {
        $order = ShipmentOrder::create(array_merge(['tracking_number' => $resi, 'marketplace' => 'Shopee', 'paid_at' => now()], $attributes));

        foreach ($items as [$product, $quantity]) {
            $order->items()->create(['sku' => $product->sku, 'quantity' => $quantity, 'product_id' => $product->id]);
        }

        if (isset($attributes['ship_by'])) {
            $order->forceFill(['ship_by' => $attributes['ship_by'], 'ship_by_source' => 'manual'])->save();
        }

        return $order;
    }

    private function receive(Product $product, int $quantity, WarehouseLocation $location): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT,
            'warehouse_id' => $this->main->id,
        ]);
        $inbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'location_id' => $location->id]);
        app(StockService::class)->postInbound($inbound);
    }
}
