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
}
