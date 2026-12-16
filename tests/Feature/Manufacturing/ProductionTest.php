<?php

namespace Tests\Feature\Manufacturing;

use App\Models\Bom;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\StockMovement;

class ProductionTest extends ManufacturingTestCase
{
    protected Material $fabric;

    protected Material $button;

    protected Product $dress;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fabric = $this->material('Kain Katun', 'm');
        $this->button = $this->material('Kancing', 'pcs');
        $this->openingStock($this->fabric, 100, 20000);
        $this->openingStock($this->button, 500, 500);
        $this->dress = $this->product('DRESS-01');

        // 1 dress = 2,2 m kain + 5 kancing, ongkos jahit 15.000.
        $this->post(route('admin.boms.store'), [
            'product_id' => $this->dress->id,
            'output_quantity' => 1,
            'extra_cost' => 15000,
            'items' => [
                ['material_id' => $this->fabric->id, 'quantity' => 2.2],
                ['material_id' => $this->button->id, 'quantity' => 5],
            ],
        ])->assertSessionHasNoErrors();
    }

    protected function plan(int $quantity = 10): ProductionOrder
    {
        $this->post(route('admin.production-orders.store'), [
            'date' => today()->toDateString(),
            'outputs' => [['product_id' => $this->dress->id, 'planned_quantity' => $quantity]],
        ])->assertSessionHasNoErrors();

        return ProductionOrder::latest('id')->firstOrFail();
    }

    public function test_pages_render(): void
    {
        $order = $this->plan();
        $bom = Bom::firstOrFail();

        foreach ([
            route('admin.boms.index'), route('admin.boms.create'), route('admin.boms.show', $bom), route('admin.boms.edit', $bom),
            route('admin.production-orders.index'), route('admin.production-orders.create'),
            route('admin.production-orders.show', $order), route('admin.production-orders.edit', $order),
            route('admin.reports.inventory-valuation'),
            route('admin.reports.inventory-valuation', ['tab' => 'materials']),
            route('admin.reports.inventory-valuation', ['tab' => 'hpp']),
        ] as $page) {
            $this->get($page)->assertOk();
        }

        $this->post(route('admin.production-orders.start', $order), ['date' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->get(route('admin.production-orders.complete', $order))->assertOk();
        $this->get(route('admin.production-orders.show', $order))->assertOk();
    }

    public function test_bom_requirement_is_calculated_for_the_plan(): void
    {
        $order = $this->plan(10);
        $lines = $order->materials()->get()->keyBy('material_id');

        $this->assertSame(22.0, $lines[$this->fabric->id]->planned_quantity);
        $this->assertSame(50.0, $lines[$this->button->id]->planned_quantity);
        $this->assertSame(ProductionOrder::STATUS_DRAFT, $order->status);
    }

    public function test_full_flow_plan_wip_complete_with_leftover_scrap_and_reject(): void
    {
        $order = $this->plan(10);
        $fabricLine = $order->materials()->where('material_id', $this->fabric->id)->first();

        // Kain dikeluarkan sedikit lebih dari resep.
        $this->post(route('admin.production-orders.start', $order), [
            'date' => today()->toDateString(),
            'issues' => [$fabricLine->id => 24],
        ])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(ProductionOrder::STATUS_IN_PROGRESS, $order->status);
        $this->assertSame(76.0, $this->fabric->fresh()->stock);
        $this->assertSame(450.0, $this->button->fresh()->stock);
        // WIP = 24 x 20.000 + 50 x 500
        $this->assertSame(505000.0, $this->balance('inventory_wip'));

        // Rencana tidak bisa diubah lagi.
        $this->get(route('admin.production-orders.edit', $order))->assertRedirect();

        // Kancing kurang: tambah bahan saat WIP.
        $this->post(route('admin.production-orders.issue', $order), [
            'material_id' => $this->button->id, 'quantity' => 10, 'date' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(440.0, $this->button->fresh()->stock);

        $output = $order->outputs()->first();
        $lines = $order->materials()->get()->keyBy('material_id');

        // Sisa + scrap melebihi bahan keluar ditolak.
        $this->post(route('admin.production-orders.complete.store', $order), [
            'date' => today()->toDateString(),
            'outputs' => [$output->id => ['good_quantity' => 9, 'reject_quantity' => 1]],
            'materials' => [$lines[$this->fabric->id]->id => ['returned_quantity' => 20, 'scrap_quantity' => 10]],
        ])->assertSessionHasErrors();

        $this->post(route('admin.production-orders.complete.store', $order), [
            'date' => today()->toDateString(),
            'extra_cost' => 150000,
            'outputs' => [$output->id => ['good_quantity' => 9, 'reject_quantity' => 1]],
            'materials' => [
                $lines[$this->fabric->id]->id => ['returned_quantity' => 1.5, 'scrap_quantity' => 0.8],
                $lines[$this->button->id]->id => ['returned_quantity' => 8, 'scrap_quantity' => 2],
            ],
        ])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(ProductionOrder::STATUS_COMPLETED, $order->status);
        $this->assertSame(77.5, $this->fabric->fresh()->stock);
        $this->assertSame(448.0, $this->button->fresh()->stock);

        // Bahan terpakai: 22,5 m x 20.000 + 52 x 500 = 476.000; + ongkos 150.000.
        $this->assertSame(476000.0, $order->material_cost);
        $this->assertSame(626000.0, $order->total_cost);

        $dress = $this->dress->fresh();
        $this->assertSame(9, $dress->stock);
        $this->assertSame(1, $dress->damaged_stock);
        // HPP per hasil bagus = 626.000 / 9
        $this->assertEqualsWithDelta(69555.56, (float) $dress->cost, 0.01);
        $this->assertTrue(StockMovement::where('reference_type', $order->getMorphClass())->where('reference_id', $order->id)->exists());

        $lines = $order->materials()->get()->keyBy('material_id');
        $this->assertSame(0.8, $lines[$this->fabric->id]->scrap_quantity);

        // WIP tertutup, barang jadi bertambah, ongkos jadi utang biaya produksi.
        // Unit cacat ikut dinilai HPP (karantina), sama dengan laporan nilai
        // persediaan: (9 + 1) x 69.555,56; nilainya mengurangi rugi produksi.
        $this->assertSame(0.0, $this->balance('inventory_wip'));
        $this->assertSame(695555.56, $this->balance('inventory_goods'));
        $this->assertSame(-69555.56, $this->balance('production_loss'));
        $this->assertEqualsWithDelta(
            (float) $this->get(route('admin.reports.inventory-valuation'))->viewData('summary')['goods'],
            $this->balance('inventory_goods'), 0.05, 'Akun persediaan sama dengan laporan nilai persediaan.');
        $this->assertSame(150000.0, $this->balance('production_cost_payable'));
        $this->assertJournalsBalanced();

        $this->get(route('admin.reports.inventory-valuation', ['tab' => 'hpp']))->assertOk();
    }

    public function test_cancelling_wip_returns_all_materials(): void
    {
        $order = $this->plan(10);
        $this->post(route('admin.production-orders.start', $order), ['date' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->post(route('admin.production-orders.cancel', $order))->assertSessionHasNoErrors();

        $this->assertSame(ProductionOrder::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(100.0, $this->fabric->fresh()->stock);
        $this->assertSame(500.0, $this->button->fresh()->stock);
        $this->assertEqualsWithDelta(20000, $this->fabric->fresh()->cost, 0.01);
        $this->assertSame(0.0, $this->balance('inventory_wip'));
        $this->assertJournalsBalanced();
    }

    public function test_starting_without_enough_material_is_refused(): void
    {
        $order = $this->plan(100); // butuh 220 m kain, stok 100 m

        $this->post(route('admin.production-orders.start', $order), ['date' => today()->toDateString()])
            ->assertSessionHasErrors('materials');

        $this->assertSame(ProductionOrder::STATUS_DRAFT, $order->fresh()->status);
        $this->assertSame(100.0, $this->fabric->fresh()->stock);
    }

    public function test_production_closes_when_materials_module_is_off(): void
    {
        \App\Models\Tenant::whereKey(1)->update(['module_overrides' => json_encode(['production' => true, 'materials' => false])]);

        $this->get(route('admin.production-orders.index'))->assertForbidden();
        $this->get(route('admin.boms.index'))->assertForbidden();
    }
}
