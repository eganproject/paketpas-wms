<?php

namespace Tests\Feature\Admin;

use App\Locations\LocationCapacity;
use App\Locations\LocationLedger;
use App\Models\Inbound;
use App\Models\LocationStock;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use App\Services\StockService;
use App\Support\Measure;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Berat, dimensi, volume (CBM), berat volumetrik, dan kapasitas rak.
 * Lihat docs/BERAT-DIMENSI.md.
 */
class ProductMeasurementTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_line_uses_carton_size_for_full_cartons_and_unit_size_for_loose_units(): void
    {
        // 250 g, 10×10×10 cm per pcs; koli isi 24: 6,5 kg, 40×30×30 cm.
        $mie = $this->product('MIE-01', [
            'weight_grams' => 250, 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 10,
            'units_per_carton' => 24,
            'carton_weight_grams' => 6500, 'carton_length_cm' => 40, 'carton_width_cm' => 30, 'carton_height_cm' => 30,
        ]);

        // 50 pcs = 2 koli + 2 lepas.
        $line = Measure::line($mie, 50);
        $this->assertEqualsWithDelta(2 * 6.5 + 2 * 0.25, $line['weight_kg'], 1e-9);
        $this->assertEqualsWithDelta(2 * 0.036 + 2 * 0.001, $line['cbm'], 1e-9);

        // Pesanan tidak dipecah menjadi koli.
        $parcel = Measure::line($mie, 50, packCartons: false);
        $this->assertEqualsWithDelta(12.5, $parcel['weight_kg'], 1e-9);
        $this->assertEqualsWithDelta(0.05, $parcel['cbm'], 1e-9);
    }

    public function test_carton_without_its_own_size_is_estimated_and_missing_data_marks_lines_incomplete(): void
    {
        $sabun = $this->product('SBN-01', ['weight_grams' => 500, 'length_cm' => 5, 'width_cm' => 5, 'height_cm' => 20, 'units_per_carton' => 12]);
        $kosong = $this->product('KSG-01');

        $carton = Measure::carton($sabun);
        $this->assertTrue($carton['estimated']);
        $this->assertEqualsWithDelta(6.0, $carton['weight_kg'], 1e-9);
        $this->assertEqualsWithDelta(0.006, $carton['cbm'], 1e-9);

        $total = Measure::total([[$sabun, 12], [$kosong, 3]]);
        $this->assertSame(2, $total['lines']);
        $this->assertSame(1, $total['incomplete']);
        $this->assertEqualsWithDelta(6.0, $total['weight_kg'], 1e-9);
        // 0,006 m³ × 1.000.000 ÷ 6000 = 1 kg volumetrik; berat asli lebih besar.
        $this->assertEqualsWithDelta(1.0, $total['volumetric_kg'], 1e-9);
        $this->assertEqualsWithDelta(6.0, $total['chargeable_kg'], 1e-9);
    }

    public function test_volumetric_divisor_follows_the_module_setting(): void
    {
        $bantal = $this->product('BTL-01', ['weight_grams' => 300, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 20]);

        $this->assertEqualsWithDelta(40 / 6, Measure::total([[$bantal, 1]])['chargeable_kg'], 1e-3);

        $this->setting('products', ['products.volumetric_divisor' => 4000]);

        $total = Measure::total([[$bantal, 1]]);
        $this->assertSame(4000, $total['divisor']);
        $this->assertEqualsWithDelta(10.0, $total['volumetric_kg'], 1e-9);
        $this->assertEqualsWithDelta(10.0, $total['chargeable_kg'], 1e-9);
    }

    public function test_bundle_measures_come_from_its_components(): void
    {
        $a = $this->product('A-01', ['weight_grams' => 200, 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 10]);
        $b = $this->product('B-01', ['weight_grams' => 100, 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 5]);
        $paket = Product::create(['sku' => 'PKT-01', 'name' => 'Paket', 'unit' => 'paket', 'min_stock' => 0, 'type' => Product::TYPE_BUNDLE]);
        $paket->bundleComponents()->createMany([['component_id' => $a->id, 'quantity' => 2], ['component_id' => $b->id, 'quantity' => 1]]);

        $unit = Measure::unit($paket->fresh());
        $this->assertEqualsWithDelta(0.5, $unit['weight_kg'], 1e-9);
        $this->assertEqualsWithDelta(0.0025, $unit['cbm'], 1e-9);
    }

    public function test_product_form_saves_measurements_and_omitted_fields_are_kept(): void
    {
        $this->post(route('admin.products.store'), [
            'sku' => 'KOPI-01', 'name' => 'Kopi Bubuk', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => 1,
            'units_per_carton' => 20,
            'weight_grams' => '250', 'length_cm' => '12', 'width_cm' => '8', 'height_cm' => '20',
            'carton_weight_grams' => '5200', 'carton_length_cm' => '50', 'carton_width_cm' => '35', 'carton_height_cm' => '42',
        ])->assertSessionHasNoErrors();

        $kopi = Product::where('sku', 'KOPI-01')->firstOrFail();
        $this->assertSame([250, 12, 8, 20, 5200, 50, 35, 42], array_values($kopi->only([
            'weight_grams', 'length_cm', 'width_cm', 'height_cm', 'carton_weight_grams', 'carton_length_cm', 'carton_width_cm', 'carton_height_cm',
        ])));

        // Form lama tanpa kolom ukuran tidak menghapusnya.
        $this->put(route('admin.products.update', $kopi), [
            'sku' => 'KOPI-01', 'name' => 'Kopi Bubuk Arabika', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(250, $kopi->refresh()->weight_grams);

        // Dikirim kosong berarti dihapus.
        $this->put(route('admin.products.update', $kopi), [
            'sku' => 'KOPI-01', 'name' => 'Kopi Bubuk Arabika', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => 1,
            'weight_grams' => '', 'carton_length_cm' => '0',
        ])->assertSessionHasNoErrors();
        $this->assertNull($kopi->refresh()->weight_grams);
        $this->assertNull($kopi->carton_length_cm);
        $this->assertSame(12, $kopi->length_cm);

        $this->put(route('admin.products.update', $kopi), [
            'sku' => 'KOPI-01', 'name' => 'Kopi', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => 1, 'height_cm' => 70000,
        ])->assertSessionHasErrors('height_cm');
    }

    public function test_variation_table_saves_measurements_per_variant(): void
    {
        $this->post(route('admin.products.groups.store'), [
            'has_variants' => 1, 'name' => 'Kaos Polos', 'unit' => 'pcs', 'is_active' => 1,
            'option1_name' => 'Ukuran',
            'options1' => [['value' => 'M'], ['value' => 'XL']],
            'variants' => [
                ['option1' => 'M', 'sku' => 'KAOS-M', 'weight_grams' => 180, 'length_cm' => 30, 'width_cm' => 25, 'height_cm' => 2],
                ['option1' => 'XL', 'sku' => 'KAOS-XL', 'weight_grams' => 220, 'units_per_carton' => 50, 'carton_weight_grams' => 11500],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(180, Product::where('sku', 'KAOS-M')->value('weight_grams'));
        $this->assertSame(2, Product::where('sku', 'KAOS-M')->value('height_cm'));
        $this->assertSame(11500, Product::where('sku', 'KAOS-XL')->value('carton_weight_grams'));

        $group = ProductGroup::where('name', 'Kaos Polos')->firstOrFail();
        $m = Product::where('sku', 'KAOS-M')->firstOrFail();
        $xl = Product::where('sku', 'KAOS-XL')->firstOrFail();

        $this->put(route('admin.products.groups.update', $group), [
            'structure' => 1, 'name' => 'Kaos Polos', 'unit' => 'pcs', 'option1_name' => 'Ukuran',
            'options1' => [['value' => 'M'], ['value' => 'XL']],
            'variants' => [
                ['id' => $m->id, 'option1' => 'M', 'sku' => 'KAOS-M', 'weight_grams' => 190],
                // Tanpa kolom ukuran: nilai lama tetap.
                ['id' => $xl->id, 'option1' => 'XL', 'sku' => 'KAOS-XL'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(190, $m->refresh()->weight_grams);
        $this->assertSame(30, $m->length_cm);
        $this->assertSame(220, $xl->refresh()->weight_grams);
    }

    public function test_inbound_page_carries_document_totals(): void
    {
        $mie = $this->product('MIE-01', [
            'weight_grams' => 250, 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 10, 'units_per_carton' => 24,
            'carton_weight_grams' => 6500, 'carton_length_cm' => 40, 'carton_width_cm' => 30, 'carton_height_cm' => 30,
        ]);
        $inbound = Inbound::create(['code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT, 'warehouse_id' => Warehouse::defaultId()]);
        // Baris berlokasi rak: relasi lokasi dimuat sebagian (id, code) dan tidak boleh membuat halaman galat.
        $rack = WarehouseLocation::create(['warehouse_id' => Warehouse::defaultId(), 'code' => 'A-01']);
        $inbound->items()->create(['product_id' => $mie->id, 'quantity' => 50, 'carton_quantity' => 2, 'units_per_carton' => 24, 'loose_quantity' => 2, 'location_id' => $rack->id]);

        $measure = $this->get(route('admin.inbounds.show', $inbound))->assertOk()->viewData('measure');

        $this->assertEqualsWithDelta(13.5, $measure['weight_kg'], 1e-9);
        $this->assertEqualsWithDelta(0.074, $measure['cbm'], 1e-9);
        $this->assertSame(0, $measure['incomplete']);
    }

    public function test_location_capacity_usage_warning_block_and_alternative_suggestion(): void
    {
        $main = Warehouse::default();
        $kardus = $this->product('KRD-01', ['weight_grams' => 2000, 'length_cm' => 50, 'width_cm' => 50, 'height_cm' => 40]); // 0,1 m³
        $small = WarehouseLocation::create(['warehouse_id' => $main->id, 'code' => 'A-01', 'pick_sequence' => 1, 'max_cbm' => 0.25]);
        $big = WarehouseLocation::create(['warehouse_id' => $main->id, 'code' => 'B-01', 'pick_sequence' => 2, 'max_cbm' => 2, 'max_weight_kg' => 100]);

        $this->receive($kardus, 2, $small);
        $this->receive($kardus, 5);

        $capacity = app(LocationCapacity::class);
        $usage = $capacity->usage([$small->id, $big->id]);
        $this->assertEqualsWithDelta(0.2, $usage[$small->id]['cbm'], 1e-9);
        $this->assertSame(80, LocationCapacity::describe($small, $usage[$small->id])['percent']);
        $this->assertSame('unlimited', LocationCapacity::describe(WarehouseLocation::create(['warehouse_id' => $main->id, 'code' => 'C-01', 'pick_sequence' => 9]), null)['state']);

        // A-01 sudah berisi barang ini tetapi tidak muat 5 lagi → saran pindah ke B-01.
        $this->assertSame($big->id, app(LocationLedger::class)->putawaySuggestion($kardus, $main->id, 5)?->id);
        $this->assertSame($small->id, app(LocationLedger::class)->putawaySuggestion($kardus, $main->id)?->id);

        // Mode bawaan: tetap disimpan dengan peringatan.
        $this->post(route('admin.location-moves.store'), [
            'warehouse_id' => $main->id,
            'items' => [['product_id' => $kardus->id, 'to_location_id' => $small->id, 'quantity' => 1]],
        ])->assertSessionHas('success', fn ($message) => str_contains($message, 'A-01 (120%)'));
        $this->assertSame(3, (int) LocationStock::where('location_id', $small->id)->value('stock'));

        // Mode tolak.
        $this->setting('locations', ['locations.capacity_mode' => 'block']);
        $this->post(route('admin.location-moves.store'), [
            'warehouse_id' => $main->id,
            'items' => [['product_id' => $kardus->id, 'to_location_id' => $small->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('items.0.to_location_id');
        $this->assertSame(3, (int) LocationStock::where('location_id', $small->id)->value('stock'));

        // Rak lain masih boleh.
        $this->post(route('admin.location-moves.store'), [
            'warehouse_id' => $main->id,
            'items' => [['product_id' => $kardus->id, 'to_location_id' => $big->id, 'quantity' => 4]],
        ])->assertSessionHasNoErrors();
    }

    public function test_location_form_saves_capacity_and_empty_clears_it(): void
    {
        $main = Warehouse::default();

        $this->post(route('admin.locations.store'), ['warehouse_id' => $main->id, 'code' => 'R-01', 'max_cbm' => '1.5', 'max_weight_kg' => '300'])
            ->assertSessionHasNoErrors();
        $rack = WarehouseLocation::where('code', 'R-01')->firstOrFail();
        $this->assertSame(1.5, $rack->max_cbm);
        $this->assertSame(300.0, $rack->max_weight_kg);

        $this->put(route('admin.locations.update', $rack), ['warehouse_id' => $main->id, 'code' => 'R-01', 'max_cbm' => '', 'max_weight_kg' => 0])
            ->assertSessionHasNoErrors();
        $this->assertNull($rack->refresh()->max_cbm);
        $this->assertNull($rack->max_weight_kg);
    }

    public function test_unit_settings_reach_the_session_with_defaults(): void
    {
        $this->assertSame('cbm', module_setting('products.volume_unit'));
        $this->assertSame('kg', module_setting('products.weight_unit'));
        $this->assertSame(6000, module_setting('products.volumetric_divisor'));

        $this->setting('products', ['products.volume_unit' => 'liter', 'products.weight_unit' => 'gram']);

        $this->assertSame('liter', module_setting('products.volume_unit'));
        $this->assertSame('gram', module_setting('products.weight_unit'));
    }

    /** @param  array<string, mixed>  $attributes */
    private function product(string $sku, array $attributes = []): Product
    {
        return Product::create(['sku' => $sku, 'name' => $sku, 'unit' => 'pcs', 'min_stock' => 0] + $attributes);
    }

    /** @param  array<string, mixed>  $values */
    private function setting(string $module, array $values): void
    {
        app(ModuleSettings::class)->put(app(ModuleRegistry::class)->find($module), $values, $this->admin);
    }

    private function receive(Product $product, int $quantity, ?WarehouseLocation $location = null): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT,
            'warehouse_id' => Warehouse::defaultId(),
        ]);
        $inbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'location_id' => $location?->id]);
        app(StockService::class)->postInbound($inbound);
    }
}
