<?php

namespace Tests\Feature\Admin;

use App\Locations\LocationLedger;
use App\Models\Inbound;
use App\Models\LocationMove;
use App\Models\LocationMovement;
use App\Models\LocationStock;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Services\StockService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Lokasi rak: saldo per lokasi di bawah saldo gudang, putaway, pindah rak,
 * pemotongan otomatis saat barang keluar, saran ambil, dan opname per rak.
 * Lihat docs/LOKASI-RAK.md.
 */
class WarehouseLocationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $item;

    protected Warehouse $main;

    protected WarehouseLocation $a1;

    protected WarehouseLocation $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->actingAs($this->admin);

        $this->main = Warehouse::default();
        $this->item = Product::create(['sku' => 'KAOS-01', 'name' => 'Kaos Polos', 'unit' => 'pcs', 'min_stock' => 0]);
        $this->a1 = WarehouseLocation::create(['warehouse_id' => $this->main->id, 'code' => 'A-01', 'pick_sequence' => 1]);
        $this->b2 = WarehouseLocation::create(['warehouse_id' => $this->main->id, 'code' => 'B-02', 'pick_sequence' => 2]);
    }

    public function test_inbound_with_a_location_places_stock_and_without_waits_for_putaway(): void
    {
        $this->receive(6, $this->a1);
        $this->receive(4);

        $this->assertSame(10, $this->item->refresh()->stock);
        $this->assertSame(6, $this->at($this->a1));
        $this->assertSame(4, $this->unplaced());
        $this->assertSame(1, LocationMovement::where('location_id', $this->a1->id)->count());
    }

    public function test_putaway_moves_unplaced_stock_into_a_rack_and_cannot_exceed_it(): void
    {
        $this->receive(5);

        $this->post(route('admin.location-moves.store'), [
            'warehouse_id' => $this->main->id,
            'items' => [['product_id' => $this->item->id, 'to_location_id' => $this->b2->id, 'quantity' => 3]],
        ])->assertSessionHas('success');

        $move = LocationMove::sole();
        $this->assertSame(LocationMove::KIND_PUTAWAY, $move->kind);
        $this->assertSame(3, $this->at($this->b2));
        $this->assertSame(2, $this->unplaced());
        $this->assertSame(5, $this->item->refresh()->stock);

        $this->post(route('admin.location-moves.store'), [
            'items' => [['product_id' => $this->item->id, 'to_location_id' => $this->b2->id, 'quantity' => 3]],
        ])->assertSessionHasErrors('items');

        $this->assertSame(3, $this->at($this->b2));
    }

    public function test_move_between_racks_checks_the_source_rack(): void
    {
        $this->receive(5, $this->a1);

        $this->post(route('admin.location-moves.store'), [
            'items' => [['product_id' => $this->item->id, 'from_location_id' => $this->a1->id, 'to_location_id' => $this->b2->id, 'quantity' => 2]],
        ])->assertSessionHas('success');

        $this->assertSame(3, $this->at($this->a1));
        $this->assertSame(2, $this->at($this->b2));
        $this->assertSame(LocationMove::KIND_MOVE, LocationMove::sole()->kind);

        $this->post(route('admin.location-moves.store'), [
            'items' => [['product_id' => $this->item->id, 'from_location_id' => $this->b2->id, 'to_location_id' => $this->a1->id, 'quantity' => 9]],
        ])->assertSessionHasErrors('items');
    }

    public function test_outbound_without_location_takes_from_racks_in_pick_order_then_unplaced(): void
    {
        $this->receive(5, $this->a1);
        $this->receive(2, $this->b2);
        $this->receive(3);

        // Bawaan: stok paling sedikit dulu → B-02 (2), lalu A-01.
        $suggestion = app(LocationLedger::class)->suggest($this->main->id, [$this->item->id => 4]);
        $this->assertSame([['id' => $this->b2->id, 'code' => 'B-02', 'quantity' => 2], ['id' => $this->a1->id, 'code' => 'A-01', 'quantity' => 2]], $suggestion[$this->item->id]['locations']);

        app(StockService::class)->postOutbound($this->outbound(4));

        $this->assertSame(0, $this->at($this->b2));
        $this->assertSame(3, $this->at($this->a1));
        $this->assertSame(3, $this->unplaced());

        // Rak habis: sisanya dari yang belum ditempatkan.
        app(StockService::class)->postOutbound($this->outbound(5));
        $this->assertSame(0, $this->at($this->a1));
        $this->assertSame(1, $this->unplaced());
        $this->assertSame(1, $this->item->refresh()->stock);
    }

    public function test_pick_strategy_by_sequence_follows_the_walking_route(): void
    {
        app(\App\Modules\ModuleSettings::class)->put(
            app(\App\Modules\ModuleRegistry::class)->find('locations'), ['locations.pick_strategy' => 'sequence'], $this->admin,
        );
        $this->receive(5, $this->a1);
        $this->receive(2, $this->b2);

        $suggestion = app(LocationLedger::class)->suggest($this->main->id, [$this->item->id => 6]);

        $this->assertSame('A-01 (5), B-02 (1)', LocationLedger::describe($suggestion[$this->item->id]));
    }

    public function test_opname_per_rack_compares_against_the_rack_and_books_the_difference_there(): void
    {
        $this->receive(5, $this->a1);
        $this->receive(4, $this->b2);

        $this->post(route('admin.opnames.store'), [
            'date' => now()->toDateString(),
            'scope' => StockOpname::SCOPE_BIN,
            'scope_value' => (string) $this->a1->id,
        ])->assertSessionHas('success');

        $opname = StockOpname::sole();
        $this->assertSame($this->a1->id, $opname->location_id);
        $this->assertSame('Rak A-01', $opname->scopeLabel());
        $item = $opname->items()->sole();
        $this->assertSame(5, $item->system_quantity);

        $this->post(route('admin.opnames.count', $opname), ['counts' => [$item->id => 3]]);
        $this->post(route('admin.opnames.submit', $opname))->assertSessionHas('success');

        $this->assertSame(3, $this->at($this->a1));
        $this->assertSame(4, $this->at($this->b2));
        $this->assertSame(7, $this->item->refresh()->stock);
    }

    public function test_inbound_location_must_belong_to_the_inbound_warehouse(): void
    {
        $other = Warehouse::create(['code' => 'SBY', 'name' => 'Surabaya']);
        $elsewhere = WarehouseLocation::create(['warehouse_id' => $other->id, 'code' => 'X-01']);

        $this->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->main->id,
            'items' => [['product_id' => $this->item->id, 'quantity' => 2, 'location_id' => $elsewhere->id]],
        ])->assertSessionHasErrors('items.0.location_id');

        $this->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->main->id,
            'items' => [
                ['product_id' => $this->item->id, 'quantity' => 2, 'location_id' => $this->a1->id],
                ['product_id' => $this->item->id, 'quantity' => 3, 'location_id' => $this->b2->id],
            ],
        ])->assertSessionHas('success');

        // Barang sama di dua rak tetap dua baris.
        $this->assertSame(2, Inbound::sole()->items()->count());
    }

    public function test_bulk_create_skips_existing_codes_and_labels_render(): void
    {
        $this->post(route('admin.locations.bulk'), [
            'prefix' => 'a', 'rack_from' => 1, 'rack_to' => 2, 'level_from' => 1, 'level_to' => 2,
        ])->assertSessionHas('success');

        $this->assertTrue(WarehouseLocation::where('code', 'A-01-02')->exists());
        $this->assertSame(6, WarehouseLocation::count());

        $this->get(route('admin.locations.labels', ['ids' => [$this->a1->id], 'layout' => 'a4-8']))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // Ukuran khusus rak dan barcode garis untuk scanner laser.
        foreach (['thermal-50x30', 'thermal-75x50', 'a4-14', 'a4-21'] as $layout) {
            $this->get(route('admin.locations.labels', ['scope' => 'filtered', 'layout' => $layout, 'code' => 'barcode']))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        }
        $this->assertFileExists(storage_path('app/barcode-cache/'.sha1('A-01-02|4|120').'.png'));
    }

    public function test_a_used_location_is_deactivated_instead_of_deleted(): void
    {
        $this->receive(1, $this->a1);

        $this->delete(route('admin.locations.destroy', $this->a1))->assertSessionHas('error');

        app(StockService::class)->postOutbound($this->outbound(1));
        $this->delete(route('admin.locations.destroy', $this->a1))->assertSessionHas('success');
        $this->assertFalse($this->a1->refresh()->is_active);

        $this->delete(route('admin.locations.destroy', $this->b2))->assertSessionHas('success');
        $this->assertNull(WarehouseLocation::find($this->b2->id));
    }

    public function test_racks_never_hold_more_than_the_warehouse_after_the_module_was_off(): void
    {
        $this->receive(5, $this->a1);

        Tenant::findOrFail(1)->forceFill(['module_overrides' => ['bin_locations' => false]])->save();
        app(StockService::class)->postOutbound($this->outbound(4));
        $this->assertSame(5, $this->at($this->a1));
        $this->get(route('admin.locations.index'))->assertForbidden();

        Tenant::findOrFail(1)->forceFill(['module_overrides' => []])->save();
        $this->receive(1);

        // Saldo gudang 2; rak dirapikan menjadi paling banyak 2.
        $this->assertSame(2, $this->item->refresh()->stock);
        $this->assertSame(2, $this->at($this->a1));
    }

    public function test_packing_list_and_queue_pages_show_locations(): void
    {
        $this->receive(3, $this->a1);
        $this->receive(2);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.location-moves.index'))
            ->assertOk()
            ->assertJsonPath('data.queue_count', 1)
            ->assertJsonPath('data.queue.data.0.unplaced', 2)
            ->assertJsonPath('data.queue.data.0.suggested_location_code', 'A-01');

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.locations.index'))
            ->assertOk()
            ->assertJsonPath('data.stats.unplaced_units', 2)
            ->assertJsonStructure(['data' => ['locations' => ['data' => [['id', 'code', 'units', 'sku_count', 'warehouse']]], 'warehouses', 'zones', 'types', 'layouts']]);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.locations.show', $this->a1))
            ->assertOk()
            ->assertJsonPath('data.totals.units', 3)
            ->assertJsonStructure(['data' => ['location', 'contents' => ['data' => [['stock', 'product']]], 'movements']]);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.location-moves.stock', ['product' => $this->item->id]))
            ->assertOk()
            ->assertJsonPath('data.unplaced', 2)
            ->assertJsonPath('data.locations.0.code', 'A-01');

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.locations.lookup', ['code' => 'a-01']))
            ->assertOk()
            ->assertJsonPath('data.location.id', $this->a1->id);
    }

    public function test_outbound_and_product_pages_show_rack_locations(): void
    {
        $this->receive(3, $this->a1);
        $this->receive(2);
        $outbound = $this->outbound(4);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.outbounds.show', $outbound))
            ->assertOk()
            ->assertJsonPath('data.pick_locations.'.$this->item->id.'.locations.0.code', 'A-01')
            ->assertJsonPath('data.pick_locations.'.$this->item->id.'.unplaced', 1);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.products.show', $this->item))
            ->assertOk()
            ->assertJsonPath('data.location_stocks.0.code', 'A-01')
            ->assertJsonPath('data.location_stocks.0.stock', 3);
    }

    public function test_staff_without_permission_cannot_manage_locations(): void
    {
        $staff = User::factory()->create();

        $this->actingAs($staff)->post(route('admin.locations.store'), ['code' => 'Z-1'])->assertForbidden();
        $this->actingAs($staff)->post(route('admin.location-moves.store'), [])->assertForbidden();
    }

    // -----------------------------------------------------------------

    private function receive(int $quantity, ?WarehouseLocation $location = null): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT,
            'warehouse_id' => $this->main->id,
        ]);
        $inbound->items()->create(['product_id' => $this->item->id, 'quantity' => $quantity, 'location_id' => $location?->id]);
        app(StockService::class)->postInbound($inbound);
    }

    private function outbound(int $quantity): Outbound
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Pembeli', 'status' => Outbound::STATUS_DRAFT, 'warehouse_id' => $this->main->id,
        ]);
        $outbound->items()->create(['product_id' => $this->item->id, 'quantity' => $quantity]);

        return $outbound->load('items.product');
    }

    private function at(WarehouseLocation $location): int
    {
        return (int) LocationStock::where('location_id', $location->id)->where('product_id', $this->item->id)->value('stock');
    }

    private function unplaced(): int
    {
        return (int) (app(LocationLedger::class)->unplacedQuery($this->main->id)->where('warehouse_stocks.product_id', $this->item->id)->first()?->unplaced ?? 0);
    }
}
