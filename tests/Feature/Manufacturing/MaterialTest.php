<?php

namespace Tests\Feature\Manufacturing;

use App\Models\Material;
use App\Models\MaterialMovement;

class MaterialTest extends ManufacturingTestCase
{
    public function test_material_pages_render(): void
    {
        $material = $this->material();
        $this->openingStock($material, 10, 20000);
        $adjustment = \App\Models\MaterialAdjustment::firstOrFail();

        foreach ([
            route('admin.materials.index'),
            route('admin.materials.create'),
            route('admin.materials.show', $material),
            route('admin.materials.edit', $material),
            route('admin.material-adjustments.index'),
            route('admin.material-adjustments.create'),
            route('admin.material-adjustments.show', $adjustment),
        ] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_material_can_be_created_with_decimal_minimum_and_custom_unit(): void
    {
        $this->post(route('admin.materials.store'), [
            'name' => 'Kain Rayon Twill',
            'category' => 'Kain',
            'unit' => 'yard',
            'min_stock' => '12.5',
        ])->assertSessionHasNoErrors();

        $material = Material::firstOrFail();
        $this->assertSame('BHN-0001', $material->code);
        $this->assertSame(12.5, $material->min_stock);
        $this->assertSame('yard', $material->unit);
    }

    public function test_adjustments_keep_moving_average_cost_and_decimal_balance(): void
    {
        $material = $this->material();

        $this->openingStock($material, 10.5, 20000);
        $this->openingStock($material, 4.5, 30000);

        $material->refresh();
        $this->assertSame(15.0, $material->stock);
        // (10,5 x 20.000 + 4,5 x 30.000) / 15 = 23.000
        $this->assertEqualsWithDelta(23000, $material->cost, 0.01);

        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(),
            'reason' => 'damaged',
            'items' => [['material_id' => $material->id, 'direction' => 'out', 'quantity' => '2.25']],
        ])->assertSessionHasNoErrors();

        $material->refresh();
        $this->assertSame(12.75, $material->stock);
        $this->assertEqualsWithDelta(23000, $material->cost, 0.01);

        $last = MaterialMovement::latest('id')->first();
        $this->assertSame('out', $last->type);
        $this->assertEqualsWithDelta(51750, $last->total_cost, 0.01);
        $this->assertSame(12.75, $last->balance_after);
    }

    public function test_stock_cannot_go_negative(): void
    {
        $material = $this->material();
        $this->openingStock($material, 3, 10000);

        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(),
            'reason' => 'lost',
            'items' => [['material_id' => $material->id, 'direction' => 'out', 'quantity' => 3.5]],
        ])->assertSessionHasErrors('items');

        $this->assertSame(3.0, $material->fresh()->stock);
    }

    public function test_unit_is_locked_after_movements_and_used_material_cannot_be_deleted(): void
    {
        $material = $this->material();
        $this->openingStock($material, 1, 1000);

        $this->put(route('admin.materials.update', $material), ['name' => $material->name, 'unit' => 'kg'])
            ->assertSessionHasErrors('unit');

        $this->delete(route('admin.materials.destroy', $material))->assertSessionHas('error');
        $this->assertModelExists($material);
    }

    public function test_opening_stock_is_journaled_against_opening_equity(): void
    {
        $material = $this->material();
        $this->openingStock($material, 10, 25000);

        $this->assertSame(250000.0, $this->balance('inventory_materials'));
        $this->assertSame(250000.0, $this->balance('opening_balance'));
        $this->assertJournalsBalanced();
    }
}
