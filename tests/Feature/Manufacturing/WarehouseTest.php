<?php

namespace Tests\Feature\Manufacturing;

use App\Models\Bom;
use App\Models\Inbound;
use App\Models\MaterialMovement;
use App\Models\MaterialWarehouseStock;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Models\WarehouseStock;

/** Bahan baku, PO, dan produksi per gudang (docs/MULTI-GUDANG.md). */
class WarehouseTest extends ManufacturingTestCase
{
    protected Warehouse $main;

    protected Warehouse $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->main = Warehouse::default();
        $this->branch = Warehouse::create(['code' => 'SBY', 'name' => 'Gudang Surabaya']);
    }

    private function materialIn(int $materialId, int $warehouseId): float
    {
        return (float) (MaterialWarehouseStock::breakdown([$materialId])[$materialId][$warehouseId] ?? 0);
    }

    public function test_adjustment_and_transfer_move_material_between_warehouses(): void
    {
        $fabric = $this->material();
        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(), 'reason' => 'opening', 'warehouse_id' => $this->branch->id,
            'items' => [['material_id' => $fabric->id, 'direction' => 'in', 'quantity' => 30, 'unit_cost' => 20000]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(30.0, $fabric->fresh()->stock);
        $this->assertSame(30.0, $this->materialIn($fabric->id, $this->branch->id));
        $this->assertSame(0.0, $this->materialIn($fabric->id, $this->main->id));

        // Gudang utama kosong: keluar dari sana ditolak.
        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(), 'reason' => 'damaged', 'warehouse_id' => $this->main->id,
            'items' => [['material_id' => $fabric->id, 'direction' => 'out', 'quantity' => 1]],
        ])->assertSessionHasErrors('items');

        // Pindah gudang wajib beda gudang.
        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(), 'reason' => 'transfer', 'warehouse_id' => $this->branch->id, 'to_warehouse_id' => $this->branch->id,
            'items' => [['material_id' => $fabric->id, 'direction' => 'out', 'quantity' => 5]],
        ])->assertSessionHasErrors('to_warehouse_id');

        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(), 'reason' => 'transfer', 'warehouse_id' => $this->branch->id, 'to_warehouse_id' => $this->main->id,
            'items' => [['material_id' => $fabric->id, 'direction' => 'in', 'quantity' => 12.5]],
        ])->assertSessionHasNoErrors();

        $fabric->refresh();
        $this->assertSame(30.0, $fabric->stock);
        $this->assertEqualsWithDelta(20000, $fabric->cost, 0.001);
        $this->assertSame(17.5, $this->materialIn($fabric->id, $this->branch->id));
        $this->assertSame(12.5, $this->materialIn($fabric->id, $this->main->id));
        $this->assertSame(12.5, MaterialMovement::where('warehouse_id', $this->main->id)->latest('id')->first()->warehouse_balance_after);
        // Pindah gudang tidak mengubah nilai persediaan: jurnalnya nol.
        $this->assertSame(600000.0, $this->balance('inventory_materials'));
        $this->assertJournalsBalanced();

        $this->get(route('admin.materials.show', $fabric))->assertOk();
        $this->get(route('admin.materials.index', ['warehouse' => $this->main->id]))->assertOk();
    }

    public function test_purchase_receipt_goes_to_chosen_warehouse(): void
    {
        $fabric = $this->material();
        $dress = $this->product('DRESS-01');
        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $this->supplier()->id, 'warehouse_id' => $this->branch->id, 'date' => today()->toDateString(), 'place' => 1,
            'items' => [
                ['item_type' => 'material', 'material_id' => $fabric->id, 'quantity' => 10, 'unit_price' => 15000],
                ['item_type' => 'product', 'product_id' => $dress->id, 'quantity' => 4, 'unit_price' => 50000],
            ],
        ])->assertSessionHasNoErrors();
        $order = PurchaseOrder::firstOrFail();
        $this->assertSame($this->branch->id, $order->warehouse_id);
        $items = $order->items()->get();

        // Sebagian ke gudang PO (bawaan), sebagian ke gudang utama.
        $this->post(route('admin.purchase-orders.receive.store', $order), [
            'date' => today()->toDateString(),
            'items' => [$items[0]->id => 6, $items[1]->id => 4],
        ])->assertSessionHasNoErrors();
        $this->post(route('admin.purchase-orders.receive.store', $order), [
            'date' => today()->toDateString(), 'warehouse_id' => $this->main->id,
            'items' => [$items[0]->id => 4],
        ])->assertSessionHasNoErrors();

        $this->assertSame(6.0, $this->materialIn($fabric->id, $this->branch->id));
        $this->assertSame(4.0, $this->materialIn($fabric->id, $this->main->id));
        $inbound = Inbound::firstOrFail();
        $this->assertSame($this->branch->id, $inbound->warehouse_id);
        $this->assertSame(4, WarehouseStock::where('warehouse_id', $this->branch->id)->where('product_id', $dress->id)->value('stock'));
    }

    public function test_production_uses_material_and_outputs_of_its_warehouse(): void
    {
        $fabric = $this->material();
        $dress = $this->product('DRESS-01');
        $bom = Bom::create(['product_id' => $dress->id, 'output_quantity' => 1]);
        $bom->items()->create(['material_id' => $fabric->id, 'quantity' => 2]);

        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(), 'reason' => 'opening', 'warehouse_id' => $this->main->id,
            'items' => [['material_id' => $fabric->id, 'direction' => 'in', 'quantity' => 30, 'unit_cost' => 10000]],
        ])->assertSessionHasNoErrors();

        $this->post(route('admin.production-orders.store'), [
            'warehouse_id' => $this->branch->id, 'date' => today()->toDateString(),
            'outputs' => [['product_id' => $dress->id, 'planned_quantity' => 5]],
        ])->assertSessionHasNoErrors();
        $order = ProductionOrder::firstOrFail();
        $this->get(route('admin.production-orders.show', $order))->assertOk();

        // Bahan ada di gudang utama, bukan di Surabaya.
        $this->post(route('admin.production-orders.start', $order), ['date' => today()->toDateString()])
            ->assertSessionHasErrors('materials');

        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(), 'reason' => 'transfer', 'warehouse_id' => $this->main->id, 'to_warehouse_id' => $this->branch->id,
            'items' => [['material_id' => $fabric->id, 'quantity' => 10]],
        ])->assertSessionHasNoErrors();

        $this->post(route('admin.production-orders.start', $order), ['date' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->materialIn($fabric->id, $this->branch->id));
        $this->assertSame(20.0, $this->materialIn($fabric->id, $this->main->id));

        $output = $order->outputs()->first();
        $this->post(route('admin.production-orders.complete.store', $order), [
            'date' => today()->toDateString(),
            'outputs' => [$output->id => ['good_quantity' => 5, 'reject_quantity' => 0]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(5, WarehouseStock::where('warehouse_id', $this->branch->id)->where('product_id', $dress->id)->value('stock'));
        $this->assertSame(5, $dress->fresh()->stock);
        $this->assertJournalsBalanced();
    }
}
