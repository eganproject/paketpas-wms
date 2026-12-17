<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Produk induk dan varian.
 *
 * Varian adalah baris products biasa: stok, SKU, dan riwayatnya tetap milik
 * varian. Induk hanya mengelompokkan dan membentuk nama varian.
 */
class ProductVariantTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        Storage::fake('public');
    }

    protected function makeGroup(): ProductGroup
    {
        $this->actingAs($this->admin)->post(route('admin.products.groups.store'), [
            'name' => 'Kaos Polos',
            'category' => 'Atasan',
            'unit' => 'pcs',
            'option1_name' => 'Warna',
            'option2_name' => 'Ukuran',
            'is_active' => 1,
            'variants' => [
                ['option1' => 'Merah', 'option2' => 'L', 'sku' => 'kaos-merah-l', 'min_stock' => 2],
                ['option1' => 'Merah', 'option2' => 'M', 'sku' => 'KAOS-MERAH-M'],
                ['option1' => 'Biru', 'option2' => 'L', 'sku' => 'KAOS-BIRU-L', 'barcode' => '899001'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return ProductGroup::firstOrFail();
    }

    public function test_group_is_created_with_variants_as_skus(): void
    {
        $group = $this->makeGroup();

        $this->assertSame(3, $group->variants()->count());

        $variant = Product::where('sku', 'KAOS-MERAH-L')->firstOrFail();
        $this->assertSame('Kaos Polos - Merah / L', $variant->name);
        $this->assertSame('Atasan', $variant->category);
        $this->assertSame(Product::TYPE_SINGLE, $variant->type);
        $this->assertSame(0, $variant->stock);
        $this->assertSame(2, $variant->min_stock);
        $this->assertSame('Merah / L', $variant->variantLabel());
        $this->assertSame('899001', Product::where('sku', 'KAOS-BIRU-L')->value('barcode'));
    }

    public function test_duplicate_combinations_are_rejected(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.groups.store'), [
            'name' => 'Kaos',
            'unit' => 'pcs',
            'option1_name' => 'Warna',
            'variants' => [
                ['option1' => 'Merah', 'sku' => 'A1'],
                ['option1' => 'merah', 'sku' => 'A2'],
            ],
        ])->assertSessionHasErrors('variants.1.option1');

        $this->assertSame(0, ProductGroup::count());
        $this->assertSame(0, Product::count());
    }

    public function test_renaming_group_renames_all_variants(): void
    {
        $group = $this->makeGroup();

        $this->actingAs($this->admin)->put(route('admin.products.groups.update', $group), [
            'name' => 'Kaos Cotton',
            'category' => 'Kaos',
            'unit' => 'pcs',
            'option1_name' => 'Warna',
            'option2_name' => 'Ukuran',
            'is_active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Kaos Cotton - Biru / L', Product::where('sku', 'KAOS-BIRU-L')->value('name'));
        $this->assertSame(3, Product::where('category', 'Kaos')->count());
    }

    public function test_existing_product_with_stock_can_be_attached_without_touching_stock(): void
    {
        $group = $this->makeGroup();
        $old = Product::create(['sku' => 'KAOS-HITAM-L', 'name' => 'Kaos hitam L', 'unit' => 'pcs']);
        $old->forceFill(['stock' => 12])->save();

        $this->actingAs($this->admin)->post(route('admin.products.groups.attach', $group), [
            'product_id' => $old->id,
            'option1' => 'Hitam',
            'option2' => 'L',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $old->refresh();
        $this->assertSame($group->id, $old->product_group_id);
        $this->assertSame('Kaos Polos - Hitam / L', $old->name);
        $this->assertSame(12, $old->stock);

        // Lepas lagi: barang tetap ada, stok tetap.
        $this->actingAs($this->admin)->delete(route('admin.products.groups.detach', [$group, $old]))->assertRedirect();
        $old->refresh();
        $this->assertNull($old->product_group_id);
        $this->assertSame(12, $old->stock);
    }

    public function test_add_variants_to_existing_group(): void
    {
        $group = $this->makeGroup();

        $this->actingAs($this->admin)->post(route('admin.products.groups.variants.store', $group), [
            'variants' => [['option1' => 'Hijau', 'option2' => 'S', 'sku' => 'KAOS-HIJAU-S']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Kaos Polos - Hijau / S', Product::where('sku', 'KAOS-HIJAU-S')->value('name'));

        $this->actingAs($this->admin)->post(route('admin.products.groups.variants.store', $group), [
            'variants' => [['option1' => 'Hijau', 'option2' => 'S', 'sku' => 'KAOS-HIJAU-S2']],
        ])->assertSessionHasErrors('variants');
    }

    public function test_editing_a_variant_keeps_name_from_group(): void
    {
        $this->makeGroup();
        $variant = Product::where('sku', 'KAOS-MERAH-M')->firstOrFail();

        $this->actingAs($this->admin)->put(route('admin.products.update', $variant), [
            'sku' => 'KAOS-MERAH-M',
            'name' => 'Nama lain',
            'unit' => 'pcs',
            'min_stock' => 3,
            'is_active' => 1,
            'option1' => 'Merah',
            'option2' => 'XL',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $variant->refresh();
        $this->assertSame('Kaos Polos - Merah / XL', $variant->name);
        $this->assertSame(3, $variant->min_stock);

        // Kombinasi yang sudah dipakai varian lain ditolak.
        $this->actingAs($this->admin)->put(route('admin.products.update', $variant), [
            'sku' => 'KAOS-MERAH-M',
            'unit' => 'pcs',
            'min_stock' => 3,
            'option1' => 'Merah',
            'option2' => 'L',
        ])->assertSessionHasErrors('option1');
    }

    public function test_deleting_group_keeps_variants_as_plain_products(): void
    {
        $group = $this->makeGroup();

        $this->actingAs($this->admin)->delete(route('admin.products.groups.destroy', $group))->assertRedirect();

        $this->assertSame(0, ProductGroup::count());
        $this->assertSame(3, Product::whereNull('product_group_id')->count());
        $this->assertSame('Kaos Polos - Merah / L', Product::where('sku', 'KAOS-MERAH-L')->value('name'));
    }

    public function test_group_image_is_used_as_variant_fallback(): void
    {
        $group = $this->makeGroup();

        $this->actingAs($this->admin)->put(route('admin.products.groups.update', $group), [
            'name' => 'Kaos Polos',
            'category' => 'Atasan',
            'unit' => 'pcs',
            'option1_name' => 'Warna',
            'option2_name' => 'Ukuran',
            'image' => UploadedFile::fake()->image('kaos.jpg'),
        ])->assertSessionHasNoErrors();

        $group->refresh();
        $this->assertNotNull($group->image_path);
        Storage::disk('public')->assertExists($group->image_path);

        $variant = Product::where('sku', 'KAOS-MERAH-L')->firstOrFail();
        $this->assertSame($group->imageUrl(), $variant->image_url);

        // Gambar varian sendiri menang atas gambar induk.
        $this->actingAs($this->admin)->put(route('admin.products.update', $variant), [
            'sku' => 'KAOS-MERAH-L', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => 1,
            'option1' => 'Merah', 'option2' => 'L',
            'image' => UploadedFile::fake()->image('merah.jpg'),
        ])->assertSessionHasNoErrors();

        $variant->refresh();
        $this->assertNotNull($variant->image_path);
        $this->assertNotSame($group->imageUrl(), $variant->image_url);
    }

    public function test_pages_render(): void
    {
        $group = $this->makeGroup();
        $variant = Product::where('sku', 'KAOS-MERAH-L')->firstOrFail();

        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk()->assertSee('Kaos Polos');
        $this->actingAs($this->admin)->get(route('admin.products.create', ['type' => 'variant']))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.products.groups.show', $group))->assertOk()->assertSee('KAOS-BIRU-L');
        $this->actingAs($this->admin)->get(route('admin.products.groups.edit', $group))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.products.index', ['type' => 'variant']))->assertOk()->assertSee('KAOS-MERAH-M');

        // URL menu lama diarahkan ke halaman Barang.
        $this->actingAs($this->admin)->get('/admin/product-groups')->assertRedirect(route('admin.products.index', ['type' => 'variant']));
        $this->actingAs($this->admin)->get('/admin/product-groups/'.$group->id)->assertRedirect(route('admin.products.groups.show', $group));
        $this->actingAs($this->admin)->get(route('admin.products.show', $variant))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.products.edit', $variant))->assertOk();
    }

    public function test_import_groups_rows_by_parent_name(): void
    {
        $csv = "SKU,Nama Barang,Kategori,Stok,Nama Induk,Warna,Ukuran\n"
            ."GMS-HITAM-S,Gamis hitam S,Gamis,5,Gamis Syari,Hitam,S\n"
            ."GMS-HITAM-M,Gamis hitam M,Gamis,7,Gamis Syari,Hitam,M\n"
            ."FLT-1,Filter Oli,Filter,3,,,\n";

        $file = UploadedFile::fake()->createWithContent('barang.csv', $csv);

        $this->actingAs($this->admin)->post(route('admin.products.import.store'), ['file' => $file])
            ->assertRedirect()->assertSessionHasNoErrors();

        $group = ProductGroup::where('name', 'Gamis Syari')->firstOrFail();
        $this->assertSame('Warna', $group->option1_name);
        $this->assertSame('Ukuran', $group->option2_name);
        $this->assertSame(2, $group->variants()->count());

        $variant = Product::where('sku', 'GMS-HITAM-M')->firstOrFail();
        $this->assertSame('Gamis Syari - Hitam / M', $variant->name);
        $this->assertSame(7, $variant->stock);

        $plain = Product::where('sku', 'FLT-1')->firstOrFail();
        $this->assertNull($plain->product_group_id);
        $this->assertSame('Filter Oli', $plain->name);
    }

    public function test_unified_form_creates_variants_with_their_own_images(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.groups.store'), [
            'has_variants' => 1,
            'type' => 'single',
            'name' => 'Hijab Segi Empat',
            'unit' => 'pcs',
            'is_active' => 1,
            'option1_name' => 'Warna',
            'option2_name' => '',
            'image' => UploadedFile::fake()->image('hijab.jpg'),
            'variants' => [
                ['option1' => 'Mocca', 'sku' => 'HJB-MOCCA', 'image' => UploadedFile::fake()->image('mocca.jpg')],
                ['option1' => 'Navy', 'sku' => 'HJB-NAVY'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $group = ProductGroup::where('name', 'Hijab Segi Empat')->firstOrFail();
        $mocca = Product::where('sku', 'HJB-MOCCA')->firstOrFail();
        $navy = Product::where('sku', 'HJB-NAVY')->firstOrFail();

        $this->assertSame('Hijab Segi Empat - Mocca', $mocca->name);
        $this->assertNotNull($mocca->image_path);
        Storage::disk('public')->assertExists($mocca->image_path);
        $this->assertNull($navy->image_path);
        $this->assertSame($group->imageUrl(), $navy->image_url);
    }

    public function test_option_photos_are_shared_by_variants_of_that_option(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.groups.store'), [
            'name' => 'Kaos Oversize',
            'unit' => 'pcs',
            'option1_name' => 'Warna',
            'option2_name' => 'Ukuran',
            'options1' => [
                ['value' => 'Hitam', 'image' => UploadedFile::fake()->image('hitam.jpg')],
                ['value' => 'Abu'],
            ],
            'options2' => [['value' => 'M'], ['value' => 'L']],
            'variants' => [
                ['option1' => 'Hitam', 'option2' => 'M', 'sku' => 'KO-HTM-M', 'units_per_carton' => 24],
                ['option1' => 'Hitam', 'option2' => 'L', 'sku' => 'KO-HTM-L'],
                ['option1' => 'Abu', 'option2' => 'M', 'sku' => 'KO-ABU-M'],
                ['option1' => 'Abu', 'option2' => 'L', 'sku' => 'KO-ABU-L', 'enabled' => 0],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $group = ProductGroup::where('name', 'Kaos Oversize')->firstOrFail()->load('variants');
        $this->assertSame(['Hitam', 'Abu'], $group->optionValues(1));
        $this->assertSame(['M', 'L'], $group->optionValues(2));
        // Kombinasi yang dimatikan tidak dibuat.
        $this->assertSame(3, $group->variants->count());
        $this->assertSame(24, Product::where('sku', 'KO-HTM-M')->value('units_per_carton'));

        $path = $group->imagePathFor('Hitam');
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(Storage::disk('public')->url($path), Product::where('sku', 'KO-HTM-L')->firstOrFail()->image_url);
        $this->assertNull(Product::where('sku', 'KO-ABU-M')->firstOrFail()->image_url);
    }

    public function test_editing_variation_table_keeps_skus_and_stock(): void
    {
        $group = $this->makeGroup();
        $merahL = Product::where('sku', 'KAOS-MERAH-L')->firstOrFail();
        $merahL->forceFill(['stock' => 9])->save();
        $biruL = Product::where('sku', 'KAOS-BIRU-L')->firstOrFail();
        $merahM = Product::where('sku', 'KAOS-MERAH-M')->firstOrFail();

        $this->actingAs($this->admin)->get(route('admin.products.groups.edit', $group))->assertOk();

        // Merah diganti nama jadi Maroon, Biru dihapus, Hijau ditambah.
        $this->actingAs($this->admin)->put(route('admin.products.groups.update', $group), [
            'structure' => 1,
            'name' => 'Kaos Polos',
            'category' => 'Atasan',
            'unit' => 'pcs',
            'option1_name' => 'Warna',
            'option2_name' => 'Ukuran',
            'options1' => [['value' => 'Maroon', 'original' => 'Merah'], ['value' => 'Hijau']],
            'options2' => [['value' => 'L'], ['value' => 'M']],
            'variants' => [
                ['id' => $merahL->id, 'option1' => 'Maroon', 'option2' => 'L', 'sku' => 'KAOS-MERAH-L', 'location' => 'A-01', 'min_stock' => 3],
                ['id' => $merahM->id, 'option1' => 'Maroon', 'option2' => 'M', 'sku' => 'KAOS-MAROON-M'],
                ['option1' => 'Hijau', 'option2' => 'L', 'sku' => 'KAOS-HIJAU-L'],
                ['option1' => 'Hijau', 'option2' => 'M', 'sku' => 'KAOS-HIJAU-M', 'enabled' => 0],
            ],
        ])->assertRedirect(route('admin.products.groups.show', $group))->assertSessionHasNoErrors();

        $merahL->refresh();
        $this->assertSame('Kaos Polos - Maroon / L', $merahL->name);
        $this->assertSame(9, $merahL->stock);
        $this->assertSame('A-01', $merahL->location);
        $this->assertSame(3, $merahL->min_stock);
        $this->assertSame('KAOS-MAROON-M', $merahM->refresh()->sku);

        // Biru tidak dihapus, hanya dinonaktifkan.
        $this->assertFalse($biruL->refresh()->is_active);
        $this->assertSame($group->id, $biruL->product_group_id);

        $this->assertTrue(Product::where('sku', 'KAOS-HIJAU-L')->firstOrFail()->is_active);
        $this->assertFalse(Product::where('sku', 'KAOS-HIJAU-M')->exists());
        $this->assertSame(['Maroon', 'Hijau'], $group->refresh()->load('variants')->optionValues(1));
    }

    public function test_editing_variation_table_rejects_taken_sku_and_clashing_combination(): void
    {
        $group = $this->makeGroup();
        $merahL = Product::where('sku', 'KAOS-MERAH-L')->firstOrFail();
        Product::create(['sku' => 'LAIN-1', 'name' => 'Barang Lain', 'unit' => 'pcs', 'type' => Product::TYPE_SINGLE]);

        $payload = fn (array $rows) => [
            'structure' => 1, 'name' => 'Kaos Polos', 'unit' => 'pcs',
            'option1_name' => 'Warna', 'option2_name' => 'Ukuran', 'variants' => $rows,
        ];

        $this->actingAs($this->admin)->put(route('admin.products.groups.update', $group), $payload([
            ['id' => $merahL->id, 'option1' => 'Merah', 'option2' => 'L', 'sku' => 'LAIN-1'],
        ]))->assertSessionHasErrors('variants.0.sku');

        // Biru / L tidak dikirim tapi masih memegang kombinasinya.
        $this->actingAs($this->admin)->put(route('admin.products.groups.update', $group), $payload([
            ['option1' => 'Biru', 'option2' => 'L', 'sku' => 'KAOS-BIRU-L2'],
        ]))->assertSessionHasErrors('variants.0.option1');
    }

    public function test_search_matches_words_in_any_order(): void
    {
        $this->makeGroup();

        $this->assertSame(2, Product::search('polos merah')->count());
        $this->assertSame(['KAOS-BIRU-L'], Product::search('biru kaos')->pluck('sku')->all());
        $this->assertSame(2, Product::search('merah')->count());
    }

    public function test_variation_form_suggests_active_location_codes(): void
    {
        $warehouse = \App\Models\Warehouse::default();
        \App\Models\WarehouseLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'B-02']);
        \App\Models\WarehouseLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'A-01']);
        \App\Models\WarehouseLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'Z-99', 'is_active' => false]);

        $this->assertSame(['A-01', 'B-02'], \App\Models\WarehouseLocation::codeSuggestions());

        $group = $this->makeGroup();
        $this->actingAs($this->admin)->get(route('admin.products.groups.edit', $group))->assertOk()->assertSee('B-02');
    }
}
