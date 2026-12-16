<?php

namespace Tests\Feature\Admin;

use App\Access\FieldAccess;
use App\Models\Outbound;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\TableExport;
use App\Support\Frontend\ViewDataSerializer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FieldAccessTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    /** @param  list<string>  $slugs */
    private function userWith(array $slugs): User
    {
        $role = Role::create(['name' => 'Uji '.uniqid(), 'slug' => 'uji-'.uniqid()]);
        $role->permissions()->sync(Permission::whereIn('slug', $slugs)->pluck('id'));

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_serializer_strips_sensitive_keys_at_every_depth(): void
    {
        $payload = ['product' => ['sku' => 'A', 'cost' => 1000, 'rows' => [['profit' => 5, 'sale_amount' => 9, 'qty' => 1]]]];

        $none = (new ViewDataSerializer($this->userWith(['products.view'])))->viewData($payload);
        $this->assertSame(['product' => ['sku' => 'A', 'rows' => [['qty' => 1]]]], $none);

        $costOnly = (new ViewDataSerializer($this->userWith(['products.view', 'fields.cost'])))->viewData($payload);
        $this->assertSame(1000, $costOnly['product']['cost']);
        $this->assertArrayNotHasKey('profit', $costOnly['product']['rows'][0]);

        $all = (new ViewDataSerializer($this->admin))->viewData($payload);
        $this->assertSame($payload, $all);
    }

    public function test_product_page_json_hides_cost_without_permission(): void
    {
        $product = Product::create(['sku' => 'BAJU-1', 'name' => 'Baju', 'unit' => 'pcs', 'min_stock' => 0, 'cost' => 45000]);
        $viewer = $this->userWith(['products.view', 'products.update']);

        $json = $this->actingAs($viewer)->getJson(route('admin.products.show', $product), ['X-Paketpas-Client' => 'next'])->assertOk()->json('data');
        $this->assertStringNotContainsString('45000', json_encode($json));

        $json = $this->actingAs($this->admin)->getJson(route('admin.products.show', $product), ['X-Paketpas-Client' => 'next'])->assertOk()->json('data');
        $this->assertStringContainsString('45000', json_encode($json));
    }

    public function test_excel_columns_marked_sensitive_are_dropped(): void
    {
        $this->actingAs($this->userWith(['products.view']));
        $export = TableExport::make('Uji')->sheet('A', [['SKU', 'text'], ['HPP', 'number', 'cost'], ['Stok', 'sum']], [['X', 500, 3]]);
        $this->assertSame([['SKU', 'text'], ['Stok', 'sum']], $export->columns());
        $sheet = $export->build()->getSheet(0);
        $values = collect($sheet->toArray())->flatten()->filter()->values()->all();
        $this->assertNotContains(500, $values);
        $this->assertNotContains('500', $values);

        $this->actingAs($this->admin);
        $export = TableExport::make('Uji')->sheet('A', [['SKU', 'text'], ['HPP', 'number', 'cost']], [['X', 500]]);
        $this->assertCount(2, $export->columns());
    }

    public function test_outbound_sale_amount_is_kept_when_editor_cannot_see_it(): void
    {
        $outbound = Outbound::create([
            'code' => 'OUT-1', 'date' => now()->toDateString(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Budi', 'sale_amount' => 450000, 'status' => Outbound::STATUS_DRAFT, 'user_id' => $this->admin->id,
        ]);

        $editor = $this->userWith(['outbounds.view', 'outbounds.update']);
        $this->assertFalse(FieldAccess::allows($editor, 'selling_price'));

        $json = $this->actingAs($editor)->getJson(route('admin.outbounds.show', $outbound), ['X-Paketpas-Client' => 'next'])->assertOk()->json('data');
        $this->assertStringNotContainsString('450000', json_encode($json));
        $this->assertNotNull($outbound->fresh()->sale_amount);
    }

    public function test_price_pages_require_selling_price_permission(): void
    {
        $user = $this->userWith(['prices.view', 'channels.view']);
        $this->actingAs($user)->get(route('admin.channels.prices.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.channels.profit.index'))->assertForbidden();

        $user = $this->userWith(['prices.view', 'channels.view', 'fields.selling_price']);
        $this->actingAs($user)->get(route('admin.channels.prices.index'))->assertOk();
        $this->actingAs($user)->get(route('admin.channels.profit.index'))->assertOk();
    }

    public function test_owner_report_hides_cost_and_profit_columns_without_permission(): void
    {
        $user = $this->userWith(['owner-reports.view', 'fields.selling_price']);

        $json = $this->actingAs($user)
            ->getJson(route('admin.reports.owner', ['tab' => 'stok']), ['X-Paketpas-Client' => 'next'])
            ->assertOk()->json('data');
        $this->assertArrayHasKey('totals', $json['data']);
        $this->assertArrayNotHasKey('stock_value', $json['data']['totals']);
        $this->assertArrayNotHasKey('idle_stock_value', $json['data']['totals']);

        $json = $this->actingAs($this->admin)
            ->getJson(route('admin.reports.owner', ['tab' => 'stok']), ['X-Paketpas-Client' => 'next'])
            ->assertOk()->json('data');
        $this->assertArrayHasKey('stock_value', $json['data']['totals']);
    }
}
