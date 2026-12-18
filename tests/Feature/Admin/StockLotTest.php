<?php

namespace Tests\Feature\Admin;

use App\Lots\LotLedger;
use App\Models\DamagedDisposal;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ReturnReceipt;
use App\Models\StockLot;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use App\Services\StockService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Batch & kedaluwarsa: saldo per batch di bawah saldo gudang, metode keluar
 * FIFO/FEFO/LIFO, batch ikut pindah gudang & karantina, kembali saat batal
 * kirim, HPP per batch. Lihat docs/BATCH-KEDALUWARSA.md.
 */
class StockLotTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $item;

    protected Warehouse $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->actingAs($this->admin);

        $this->main = Warehouse::default();
        $this->item = Product::create(['sku' => 'SERUM-01', 'name' => 'Serum Wajah', 'unit' => 'pcs', 'min_stock' => 0]);
    }

    public function test_inbound_creates_lots_from_code_or_document_number(): void
    {
        $this->receive(5, 'b-001', now()->addMonths(6)->toDateString());
        $first = Inbound::sole();
        $this->receive(3);

        $this->assertSame(8, $this->item->refresh()->stock);
        $this->assertSame(5, $this->lot('B-001')->stock);
        $this->assertSame(3, $this->lot(Inbound::latest('id')->first()->code)->stock);
        $this->assertSame('B-001', $first->items()->sole()->lot_code);
    }

    public function test_fifo_takes_old_stock_first_and_unlotted_stock_counts_as_oldest(): void
    {
        // Stok sebelum modul menyala: tanpa batch.
        Tenant::findOrFail(1)->forceFill(['module_overrides' => ['lot_tracking' => false]])->save();
        $this->receive(2);
        Tenant::findOrFail(1)->forceFill(['module_overrides' => []])->save();

        $this->travel(-2)->days();
        $this->receive(3, 'LAMA');
        $this->travelBack();
        $this->receive(4, 'BARU');

        $this->ship(4);

        $this->assertSame(1, $this->lot('LAMA')->stock);
        $this->assertSame(4, $this->lot('BARU')->stock);
        $this->assertSame(5, $this->item->refresh()->stock);
    }

    public function test_fefo_takes_the_earliest_expiry_first_and_expired_last(): void
    {
        $this->setting(['lots.method' => 'fefo']);

        $this->receive(3, 'JUNI', now()->addMonths(6)->toDateString());
        $this->receive(3, 'MARET', now()->addMonths(3)->toDateString());
        $this->receive(3, 'TANPA-TGL');
        $this->receive(3, 'BASI', now()->subDay()->toDateString());

        $suggestion = app(LotLedger::class)->suggest($this->main->id, [$this->item->id => 5]);
        $this->assertSame(['MARET', 'JUNI'], array_column($suggestion[$this->item->id]['lots'], 'code'));
        $this->assertStringStartsWith('MARET exp', LotLedger::describe($suggestion[$this->item->id]));

        $this->ship(10);

        $this->assertSame(0, $this->lot('MARET')->stock);
        $this->assertSame(0, $this->lot('JUNI')->stock);
        $this->assertSame(0, $this->lot('TANPA-TGL')->stock);
        // Yang kedaluwarsa paling akhir.
        $this->assertSame(2, $this->lot('BASI')->stock);
        $this->assertSame(StockLot::STATUS_EXPIRED, $this->lot('BASI')->expiry_status);
    }

    public function test_lifo_takes_the_newest_batch_first(): void
    {
        $this->setting(['lots.method' => 'lifo', 'lots.costing' => 'lot']);

        $this->travel(-1)->days();
        $this->receive(3, 'LAMA');
        $this->travelBack();
        $this->receive(3, 'BARU');

        $this->ship(4);

        $this->assertSame(0, $this->lot('BARU')->stock);
        $this->assertSame(2, $this->lot('LAMA')->stock);
        // LIFO tidak dipakai untuk HPP (PSAK 14): tetap rata-rata.
        $this->assertSame(LotLedger::COST_AVERAGE, LotLedger::costing());
    }

    public function test_transfer_carries_the_same_batches_to_the_destination(): void
    {
        $other = Warehouse::create(['code' => 'SBY', 'name' => 'Surabaya']);
        $expiry = now()->addMonths(2)->toDateString();
        $this->travel(-1)->days();
        $this->receive(4, 'A1', $expiry);
        $this->travelBack();
        $this->receive(4, 'A2');

        $transfer = StockTransfer::create([
            'code' => 'PS-1', 'date' => now(), 'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $other->id,
            'status' => StockTransfer::STATUS_DRAFT,
        ]);
        $transfer->items()->create(['product_id' => $this->item->id, 'quantity' => 5]);
        app(StockService::class)->postTransfer($transfer);

        $this->assertSame(0, $this->lot('A1')->stock);
        $this->assertSame(3, $this->lot('A2')->stock);
        $moved = StockLot::where('warehouse_id', $other->id)->orderBy('received_at')->get();
        $this->assertSame(['A1', 'A2'], $moved->pluck('lot_code')->all());
        $this->assertSame([4, 1], $moved->pluck('stock')->all());
        $this->assertSame($expiry, $moved->first()->expiry_date->toDateString());
    }

    public function test_cancelled_shipment_returns_units_to_the_batch_they_left(): void
    {
        $this->receive(2, 'X');
        $this->receive(5, 'Y');

        $outbound = $this->ship(4);
        $this->assertSame(0, $this->lot('X')->stock);
        $this->assertSame(3, $this->lot('Y')->stock);

        app(StockService::class)->reverseOutbound($outbound, 'Batal');

        $this->assertSame(2, $this->lot('X')->stock);
        $this->assertSame(5, $this->lot('Y')->stock);
    }

    public function test_quarantine_moves_the_chosen_batch_to_damaged_and_keeps_it(): void
    {
        $this->receive(3, 'OK');
        $this->receive(2, 'EXP', now()->subDay()->toDateString());
        $lot = $this->lot('EXP');

        $this->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'bucket' => StockMovement::BUCKET_GOOD,
            'action' => DamagedDisposal::ACTION_WRITE_OFF,
            'quantities' => [$this->item->id => 2],
            'lot_id' => $lot->id,
            'process' => 1,
        ])->assertSessionHasNoErrors();

        $lot->refresh();
        $this->assertSame(0, $lot->stock);
        $this->assertSame(2, $lot->damaged_stock);
        $this->assertSame(3, $this->lot('OK')->stock);
        $this->assertSame(2, $this->item->refresh()->damaged_stock);
    }

    public function test_return_without_batch_goes_back_to_the_shipped_batch(): void
    {
        $this->receive(5, 'R1');
        $outbound = $this->ship(2);

        $return = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(), 'date' => now(), 'type' => ReturnReceipt::TYPE_REGULAR,
            'status' => ReturnReceipt::STATUS_DRAFT, 'warehouse_id' => $this->main->id, 'sender' => 'Pembeli',
        ]);
        $return->items()->create(['product_id' => $this->item->id, 'quantity' => 1, 'good_quantity' => 1, 'damaged_quantity' => 0, 'lot_code' => 'RX']);
        app(StockService::class)->postReturn($return->fresh());

        $this->assertSame(1, $this->lot('RX')->stock);
        $this->assertSame(3, $this->lot('R1')->stock);
        $this->assertNotNull($outbound);
    }

    public function test_lot_costing_values_the_shipment_at_the_batch_cost(): void
    {
        $this->setting(['lots.costing' => 'lot']);
        $this->travel(-1)->days();
        $this->receive(2, 'MURAH', null, 10000);
        $this->travelBack();
        $this->receive(2, 'MAHAL', null, 20000);

        // HPP barang = rata-rata lapisan yang tersisa.
        $this->assertEqualsWithDelta(15000, (float) $this->item->refresh()->cost, 0.01);

        $outbound = $this->ship(3);
        $movement = StockMovement::where('reference_type', $outbound->getMorphClass())->where('reference_id', $outbound->id)->sole();

        $this->assertEqualsWithDelta((2 * 10000 + 20000) / 3, (float) $movement->unit_cost, 0.01);
        $this->assertEqualsWithDelta(20000, (float) $this->item->refresh()->cost, 0.01);
    }

    public function test_same_batch_code_with_a_different_expiry_is_rejected(): void
    {
        $this->receive(1, 'B9', '2027-05-01');

        $this->expectException(ValidationException::class);
        $this->receive(1, 'B9', '2027-06-01');
    }

    public function test_inbound_form_can_require_batch_and_expiry(): void
    {
        $this->setting(['lots.require_inbound' => true, 'lots.require_expiry' => true]);

        $this->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'items' => [['product_id' => $this->item->id, 'quantity' => 2]],
        ])->assertSessionHasErrors(['items.0.lot_code', 'items.0.expiry_date']);

        $this->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'items' => [
                ['product_id' => $this->item->id, 'quantity' => 2, 'lot_code' => 'k1', 'expiry_date' => '2027-08-01'],
                ['product_id' => $this->item->id, 'quantity' => 1, 'lot_code' => 'k2', 'expiry_date' => '2027-09-01'],
            ],
        ])->assertSessionHas('success');

        $this->assertSame(['K1', 'K2'], Inbound::sole()->items()->orderBy('lot_code')->pluck('lot_code')->all());
    }

    public function test_pages_show_lots_and_expiry_warnings(): void
    {
        $this->receive(4, 'SEGERA', now()->addDays(10)->toDateString());
        $this->receive(2, 'AMAN', now()->addYear()->toDateString());
        $outbound = $this->draftOutbound(3);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.lots.index', ['status' => 'near']))
            ->assertOk()
            ->assertJsonPath('data.stats.near_lots', 1)
            ->assertJsonPath('data.lots.data.0.lot_code', 'SEGERA')
            ->assertJsonPath('data.lots.data.0.expiry_status', StockLot::STATUS_NEAR);

        $lot = $this->lot('SEGERA');
        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.lots.show', $lot))
            ->assertOk()
            ->assertJsonPath('data.lot.lot_code', 'SEGERA')
            ->assertJsonPath('data.movements.0.quantity', 4);

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.outbounds.show', $outbound))
            ->assertOk()
            ->assertJsonPath('data.pick_lots.'.$this->item->id.'.lots.0.code', 'SEGERA');

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.products.show', $this->item))
            ->assertOk()
            ->assertJsonPath('data.lot_stocks.0.lot_code', 'SEGERA');

        $this->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertJsonPath('data.expiry.near', 1);

        $this->flushHeaders();
        $this->put(route('admin.lots.update', $lot), ['lot_code' => 'segera-2', 'expiry_date' => now()->addDays(40)->toDateString()])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('SEGERA-2', $lot->refresh()->lot_code);

        $this->put(route('admin.lots.update', $lot), ['lot_code' => 'AMAN'])->assertSessionHasErrors('lot_code');

        $this->get(route('admin.lots.export'))->assertOk();
    }

    public function test_module_off_hides_the_menu_and_keeps_stock_working(): void
    {
        Tenant::findOrFail(1)->forceFill(['module_overrides' => ['lot_tracking' => false]])->save();

        $this->receive(3, 'Z');
        $this->ship(1);

        $this->assertSame(0, StockLot::count());
        $this->assertSame(2, $this->item->refresh()->stock);
        $this->get(route('admin.lots.index'))->assertForbidden();
    }

    public function test_staff_without_manage_permission_cannot_edit_lots(): void
    {
        $this->receive(1, 'S1');
        $staff = User::factory()->create();

        $this->actingAs($staff)->put(route('admin.lots.update', $this->lot('S1')), ['lot_code' => 'X'])->assertForbidden();
    }

    // -----------------------------------------------------------------

    private function setting(array $values): void
    {
        app(ModuleSettings::class)->put(app(ModuleRegistry::class)->find('lots'), $values, $this->admin);
    }

    private function receive(int $quantity, ?string $code = null, ?string $expiry = null, ?float $cost = null): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT,
            'warehouse_id' => $this->main->id,
        ]);
        $inbound->items()->create([
            'product_id' => $this->item->id, 'quantity' => $quantity,
            'lot_code' => $code ? LotLedger::normalizeCode($code) : null, 'expiry_date' => $expiry, 'unit_cost' => $cost,
        ]);
        app(StockService::class)->postInbound($inbound);
    }

    private function draftOutbound(int $quantity): Outbound
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Pembeli', 'status' => Outbound::STATUS_DRAFT, 'warehouse_id' => $this->main->id,
        ]);
        $outbound->items()->create(['product_id' => $this->item->id, 'quantity' => $quantity]);

        return $outbound->load('items.product');
    }

    private function ship(int $quantity): Outbound
    {
        $outbound = $this->draftOutbound($quantity);
        app(StockService::class)->postOutbound($outbound);

        return $outbound->refresh();
    }

    private function lot(string $code): StockLot
    {
        return StockLot::where('product_id', $this->item->id)->where('warehouse_id', $this->main->id)->where('lot_code', $code)->firstOrFail();
    }
}
