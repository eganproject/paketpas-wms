<?php

namespace Tests\Feature\Frontend;

use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\ProductGroup;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Barang di tampilan Next.js
 * (frontend/src/app/products).
 */
class ProductsPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    protected function next(string $uri): TestResponse
    {
        return $this->actingAs($this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    public function test_index_sends_computed_fields_and_trends(): void
    {
        $shirt = Product::create(['sku' => 'KAOS', 'name' => 'Kaos', 'unit' => 'pcs', 'min_stock' => 5]);
        $shirt->forceFill(['stock' => 3])->save();
        StockMovement::create(['product_id' => $shirt->id, 'type' => 'in', 'bucket' => 'good', 'quantity' => 3, 'balance_after' => 3, 'description' => 'Awal']);

        $bundle = Product::create(['sku' => 'PAKET', 'name' => 'Paket', 'unit' => 'set', 'min_stock' => 0, 'type' => Product::TYPE_BUNDLE]);
        ProductBundleItem::create(['bundle_id' => $bundle->id, 'component_id' => $shirt->id, 'quantity' => 1]);

        $response = $this->next(route('admin.products.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.products.index')
            ->assertJsonStructure(['data' => [
                'products' => ['data' => [['id', 'sku', 'name', 'unit', 'stock', 'min_stock', 'is_bundle', 'is_variant', 'variant_label', 'image_url', 'available_stock', 'stock_status']], 'meta'],
                'categories', 'summary' => ['total', 'units', 'low', 'out', 'bundles'], 'trends',
            ]]);

        $rows = collect($response->json('data.products.data'))->keyBy('sku');
        $this->assertSame('menipis', $rows['KAOS']['stock_status']);
        $this->assertTrue($rows['PAKET']['is_bundle']);
        $this->assertSame(3, $rows['PAKET']['available_stock']);

        // Grafik mini: 14 titik, saldo terakhir = saldo sekarang; paket tanpa grafik.
        $trend = $response->json('data.trends.'.$shirt->id);
        $this->assertCount(14, $trend);
        $this->assertSame(3, end($trend));
        $this->assertSame(0, $trend[0]);
        $this->assertNull($response->json('data.trends.'.$bundle->id));
    }

    public function test_blade_index_does_not_compute_trends(): void
    {
        $this->actingAs($this->admin)->get(route('admin.products.index'))
            ->assertOk()
            ->assertViewHas('trends', []);
    }

    public function test_show_sends_movements_with_source_and_variant_siblings(): void
    {
        $group = ProductGroup::create(['name' => 'Kaos Polos', 'option1_name' => 'Warna']);
        $red = Product::create(['sku' => 'K-M', 'name' => 'Kaos Polos - Merah', 'unit' => 'pcs', 'min_stock' => 0, 'product_group_id' => $group->id, 'option1' => 'Merah']);
        Product::create(['sku' => 'K-B', 'name' => 'Kaos Polos - Biru', 'unit' => 'pcs', 'min_stock' => 0, 'product_group_id' => $group->id, 'option1' => 'Biru']);
        StockMovement::create(['product_id' => $red->id, 'type' => 'out', 'bucket' => 'good', 'quantity' => 2, 'balance_after' => 0, 'description' => 'Keluar']);

        $this->next(route('admin.products.show', $red))
            ->assertOk()
            ->assertJsonPath('data.product.is_variant', true)
            ->assertJsonPath('data.product.variant_label', 'Merah')
            ->assertJsonCount(2, 'data.product.group.variants')
            ->assertJsonPath('data.product.group.variants.0.variant_label', 'Biru')
            ->assertJsonPath('data.movements.data.0.is_incoming', false)
            ->assertJsonPath('data.movements.data.0.source_label', 'Lainnya')
            ->assertJsonStructure(['data' => ['committed', 'product' => ['bundle_components', 'part_of_bundles']]]);
    }

    public function test_create_and_edit_send_catalog_and_lock_flag(): void
    {
        $plain = Product::create(['sku' => 'BARU', 'name' => 'Baru', 'unit' => 'pcs', 'min_stock' => 0]);
        $used = Product::create(['sku' => 'LAMA', 'name' => 'Lama', 'unit' => 'pcs', 'min_stock' => 0]);
        StockMovement::create(['product_id' => $used->id, 'type' => 'in', 'bucket' => 'good', 'quantity' => 1, 'balance_after' => 1, 'description' => 'Awal']);

        $this->next(route('admin.products.create'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.products.create')
            ->assertJsonStructure(['data' => ['catalog']]);

        $this->next(route('admin.products.edit', $plain))
            ->assertOk()
            ->assertJsonPath('data.product.sku', 'BARU')
            ->assertJsonPath('data.locked_to_single', false)
            ->assertJsonStructure(['data' => ['catalog', 'product' => ['bundle_components']]]);

        $this->next(route('admin.products.edit', $used))->assertJsonPath('data.locked_to_single', true);

        // Tampilan Blade tidak berubah.
        $this->actingAs($this->admin)->get(route('admin.products.edit', $used))
            ->assertOk()
            ->assertViewMissing('locked_to_single');
    }

    public function test_import_page_sends_history(): void
    {
        $this->next(route('admin.products.import'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.products.import')
            ->assertJsonPath('data.history', []);
    }

    public function test_labels_page_preselects_ids_and_group_variants(): void
    {
        $group = ProductGroup::create(['name' => 'Kaos Polos', 'option1_name' => 'Warna']);
        $red = Product::create(['sku' => 'K-M', 'name' => 'Kaos Polos - Merah', 'unit' => 'pcs', 'min_stock' => 0, 'product_group_id' => $group->id, 'option1' => 'Merah']);
        $single = Product::create(['sku' => 'TOPI', 'name' => 'Topi', 'unit' => 'pcs', 'min_stock' => 0]);

        $this->next(route('admin.products.labels', ['ids' => [$single->id]]))
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.sku', 'TOPI')
            ->assertJsonPath('data.items.0.copies', 1)
            ->assertJsonPath('data.groups.0.variants.0.variant', 'Merah')
            ->assertJsonPath('data.defaultLayout', 'a4-40')
            ->assertJsonStructure(['data' => ['catalog', 'layouts' => ['a4-40' => ['label', 'hint', 'sheet', 'cols', 'per_page', 'gap_x', 'stacked']], 'maxLabels', 'maxCopies']]);

        $this->next(route('admin.products.labels', ['group' => $group->id]))
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $red->id)
            ->assertJsonPath('data.items.0.variant', 'Merah');
    }

    public function test_variant_group_pages_send_group_without_recursion(): void
    {
        $group = ProductGroup::create(['name' => 'Kaos Polos', 'unit' => 'pcs', 'option1_name' => 'Warna', 'option2_name' => 'Ukuran']);
        Product::create(['sku' => 'K-M-L', 'name' => 'Kaos Polos - Merah / L', 'unit' => 'pcs', 'min_stock' => 0, 'product_group_id' => $group->id, 'option1' => 'Merah', 'option2' => 'L']);
        Product::create(['sku' => 'TOPI', 'name' => 'Topi', 'unit' => 'pcs', 'min_stock' => 0]);

        $response = $this->next(route('admin.products.groups.show', $group))
            ->assertOk()
            ->assertJsonPath('view', 'admin.products.groups.show')
            ->assertJsonPath('data.group.has_second_option', true)
            ->assertJsonPath('data.group.variants.0.variant_label', 'Merah / L')
            ->assertJsonPath('data.group.variants.0.group.name', 'Kaos Polos')
            ->assertJsonPath('data.candidates.0.sku', 'TOPI')
            ->assertJsonStructure(['data' => ['committed']]);
        $this->assertArrayNotHasKey('variants', $response->json('data.group.variants.0.group'));

        $this->next(route('admin.products.groups.edit', $group))
            ->assertOk()
            ->assertJsonPath('data.group.option2_name', 'Ukuran');
    }

    public function test_variant_group_actions_answer_with_redirects(): void
    {
        $group = ProductGroup::create(['name' => 'Kaos Polos', 'unit' => 'pcs', 'option1_name' => 'Warna']);
        $topi = Product::create(['sku' => 'TOPI', 'name' => 'Topi', 'unit' => 'pcs', 'min_stock' => 0]);
        $headers = ['X-Paketpas-Client' => 'next'];

        $this->actingAs($this->admin)
            ->postJson(route('admin.products.groups.variants.store', $group), ['variants' => [['option1' => 'Merah', 'sku' => 'k-m', 'min_stock' => 0]]], $headers)
            ->assertOk()
            ->assertJsonPath('flash.success', '1 varian ditambahkan.');
        $this->assertDatabaseHas('products', ['sku' => 'K-M', 'product_group_id' => $group->id]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.products.groups.variants.store', $group), ['variants' => [['option1' => 'merah', 'sku' => 'K-M2']]], $headers)
            ->assertStatus(422)
            ->assertJsonPath('errors.variants.0', 'Varian merah sudah ada di Kaos Polos.');

        $this->actingAs($this->admin)
            ->postJson(route('admin.products.groups.attach', $group), ['product_id' => $topi->id, 'option1' => 'Biru'], $headers)
            ->assertOk();
        $this->assertSame($group->id, $topi->fresh()->product_group_id);

        $this->actingAs($this->admin)
            ->deleteJson(route('admin.products.groups.detach', [$group, $topi]), [], $headers)
            ->assertOk();
        $this->assertNull($topi->fresh()->product_group_id);

        $this->actingAs($this->admin)
            ->post(route('admin.products.groups.update', $group), ['_method' => 'PUT', 'name' => 'Kaos Oblong', 'unit' => 'pcs', 'option1_name' => 'Warna', 'is_active' => '1', 'remove_image' => '0'], $headers + ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('redirect', '/admin/products/variants/'.$group->id);
        $this->assertDatabaseHas('products', ['sku' => 'K-M', 'name' => 'Kaos Oblong - Merah']);

        $this->actingAs($this->admin)
            ->deleteJson(route('admin.products.groups.destroy', $group), [], $headers)
            ->assertOk()
            ->assertJsonPath('redirect', '/admin/products');
    }
}
