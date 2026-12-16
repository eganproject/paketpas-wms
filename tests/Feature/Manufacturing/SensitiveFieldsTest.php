<?php

namespace Tests\Feature\Manufacturing;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

/** HPP bahan, WIP, dan laporan nilai ikut izin data sensitif fields.cost. */
class SensitiveFieldsTest extends ManufacturingTestCase
{
    /** @param  list<string>  $slugs */
    private function userWith(array $slugs): User
    {
        $role = Role::create(['name' => 'Uji '.uniqid(), 'slug' => 'uji-'.uniqid()]);
        $role->permissions()->sync(Permission::whereIn('slug', $slugs)->pluck('id'));

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_material_cost_and_stock_value_hidden_without_cost_permission(): void
    {
        $material = $this->material();
        $this->openingStock($material, 10, 23457);

        $staff = $this->userWith(['materials.view']);
        $json = json_encode($this->actingAs($staff)->getJson(route('admin.materials.show', $material), ['X-Paketpas-Client' => 'next'])->assertOk()->json('data'));
        $this->assertStringNotContainsString('23457', $json);
        $index = $this->getJson(route('admin.materials.index'), ['X-Paketpas-Client' => 'next'])->assertOk()->json('data');
        $this->assertArrayNotHasKey('stock_value', $index['summary']);

        $json = json_encode($this->actingAs($this->userWith(['materials.view', 'fields.cost']))->getJson(route('admin.materials.show', $material), ['X-Paketpas-Client' => 'next'])->json('data'));
        $this->assertStringContainsString('23457', $json);
    }

    public function test_value_reports_need_cost_and_profit_permissions(): void
    {
        $this->actingAs($this->userWith(['inventory-valuation.view']))->get(route('admin.reports.inventory-valuation'))->assertForbidden();
        $this->actingAs($this->userWith(['inventory-valuation.view', 'fields.cost']))->get(route('admin.reports.inventory-valuation'))->assertOk();

        $this->actingAs($this->userWith(['financial-reports.view', 'fields.cost']))->get(route('admin.financial-reports.profit-loss'))->assertForbidden();
        $this->actingAs($this->userWith(['financial-reports.view', 'fields.cost', 'fields.profit']))->get(route('admin.financial-reports.profit-loss'))->assertOk();
    }
}
