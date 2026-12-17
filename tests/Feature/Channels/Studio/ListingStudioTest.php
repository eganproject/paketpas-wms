<?php

namespace Tests\Feature\Channels\Studio;

use App\Channels\Data\ProductDraft;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ListingCategoryMap;
use App\Models\ListingCopyBatch;
use App\Models\ListingCopyItem;
use App\Models\ListingPublication;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Salin & Terbitkan Produk: terbitkan dari Paketpas, salin antar toko,
 * pemetaan kategori, pratinjau, antrean & log, perbarui dari master.
 */
class ListingStudioTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $admin;

    private ChannelAccount $shopA;

    private ChannelAccount $shopB;

    private ProductGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->shopA = $this->account('SHOP-A', ['name' => 'Toko Alfa']);
        $this->shopB = $this->account('SHOP-B', ['name' => 'Toko Beta']);

        Storage::disk('public')->put('products/kaos.jpg', 'gambar-kaos');
        Storage::disk('public')->put('products/kaos-merah.jpg', 'gambar-merah');

        $this->group = ProductGroup::create([
            'name' => 'Kaos Polos Katun Combed 30s Premium',
            'category' => 'Kaos',
            'unit' => 'pcs',
            'description' => "Kaos polos bahan katun combed 30s, adem dan tidak berbulu.\n\nUkuran M dan L.",
            'option1_name' => 'Warna',
            'option2_name' => 'Ukuran',
            'image_path' => 'products/kaos.jpg',
            'options' => [
                'option1' => [['value' => 'Merah', 'image_path' => 'products/kaos-merah.jpg'], ['value' => 'Hitam']],
                'option2' => [['value' => 'M'], ['value' => 'L']],
            ],
        ]);

        foreach ([['Merah', 'M', 5], ['Merah', 'L', 3], ['Hitam', 'M', 0], ['Hitam', 'L', 2]] as [$color, $size, $stock]) {
            $this->product("KAOS-{$color}-{$size}", $stock, [
                'name' => "Kaos Polos - {$color} / {$size}",
                'product_group_id' => $this->group->id,
                'option1' => $color,
                'option2' => $size,
                'category' => 'Kaos',
            ])->forceFill(['base_price' => 50000, 'cost' => 30000, 'weight_grams' => 200])->save();
        }
    }

    private function next(): static
    {
        return $this->actingAs($this->admin)->withHeader('X-Paketpas-Client', 'next');
    }

    private function mapKaos(): void
    {
        $this->actingAs($this->admin)->put(route('admin.channels.studio.maps'), [
            'source_key' => 'paketpas:kaos',
            'source_label' => 'Kaos',
            'account' => $this->shopA->id,
            'target_category_id' => '101',
            'attributes' => [['id' => '1', 'name' => 'Merek', 'values' => [['id' => '11', 'name' => 'Tanpa Merek']]]],
        ])->assertSessionHasNoErrors();
    }

    public function test_publishing_a_paketpas_product_with_variants_creates_the_listing_and_links_skus(): void
    {
        $this->mapKaos();
        $map = ListingCategoryMap::query()->sole();
        $this->assertSame(['101', 'Fashion › Kaos'], [$map->target_category_id, $map->target_category_name]);

        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => 'paketpas',
            'targets' => [$this->shopA->id],
            'refs' => ['group:'.$this->group->id],
            'options' => ['price_round' => 1000, 'stock_mode' => 'paketpas', 'listed' => true],
        ])->assertRedirect(route('admin.channels.studio.index', ['tab' => 'riwayat']));

        $item = ListingCopyItem::query()->sole();
        $this->assertSame(ListingCopyItem::STATUS_SUCCESS, $item->status, (string) $item->message);
        $this->assertSame('P9000', $item->target_external_product_id);

        $request = $this->fake->created[0]['request'];
        $this->assertSame('Kaos Polos Katun Combed 30s Premium', $request->title);
        $this->assertSame('101', $request->categoryId);
        $this->assertSame(200, $request->weightGrams);
        $this->assertSame([['id' => '1', 'values' => [['id' => '11', 'name' => 'Tanpa Merek']]]], $request->attributes);
        $this->assertSame(['Warna', 'Ukuran'], array_column($request->tiers, 'name'));
        $this->assertSame(['Merah', 'Hitam'], array_column($request->tiers[0]['options'], 'value'));
        $this->assertNotNull($request->tiers[0]['options'][0]['image'], 'foto opsi Merah ikut diunggah');
        $this->assertCount(4, $request->skus);
        $merahM = collect($request->skus)->firstWhere('sku', 'KAOS-Merah-M');
        $this->assertSame([['Merah', 'M'], 50000.0, 5], [$merahM['options'], $merahM['price'], $merahM['stock']]);
        $this->assertCount(2, $request->images);

        $listings = ChannelListing::query()->where('channel_account_id', $this->shopA->id)->get()->keyBy('external_sku');
        $this->assertCount(4, $listings);
        $this->assertSame(Product::where('sku', 'KAOS-Merah-M')->value('id'), $listings['KAOS-Merah-M']->product_id);
        $this->assertSame(ChannelListing::MATCH_MANUAL, $listings['KAOS-Merah-M']->match_type);

        $publication = ListingPublication::query()->sole();
        $this->assertSame('group:'.$this->group->id, $publication->source_ref);

        $batch = ListingCopyBatch::query()->sole();
        $this->assertSame([ListingCopyBatch::STATUS_DONE, 1, 0], [$batch->status, $batch->succeeded, $batch->failed]);

        // Terbit kedua ke toko yang sama dilewati (tidak dobel).
        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => 'paketpas', 'targets' => [$this->shopA->id], 'refs' => ['group:'.$this->group->id],
        ]);
        $this->assertSame(ListingCopyItem::STATUS_SKIPPED, ListingCopyItem::query()->latest('id')->first()->status);
        $this->assertCount(1, $this->fake->created);
    }

    public function test_preview_lists_problems_and_failed_items_can_be_retried(): void
    {
        Product::query()->update(['weight_grams' => null]);

        $this->next()->post(route('admin.channels.studio.prepare'), [
            'source' => 'paketpas',
            'targets' => [$this->shopA->id],
            'refs' => ['group:'.$this->group->id],
        ])->assertOk()
            ->assertJsonPath('data.rows.0.ok', false)
            ->assertJsonPath('data.categories.0.source_key', 'paketpas:kaos')
            ->assertJsonPath('data.categories.0.map', null)
            ->assertSee('Berat paket belum diisi')
            ->assertSee('belum dipetakan');

        // Berat diisi di pratinjau → lolos dan disimpan ke data barang.
        $this->mapKaos();
        $this->next()->post(route('admin.channels.studio.prepare'), [
            'source' => 'paketpas',
            'targets' => [$this->shopA->id],
            'refs' => ['group:'.$this->group->id],
            'overrides' => ['group:'.$this->group->id => ['weight_grams' => 250]],
        ])->assertOk()->assertJsonPath('data.rows.0.ok', true)->assertJsonPath('data.rows.0.weight_grams', 250);

        $this->fake->rejectCreate['Kaos Polos Katun Combed 30s Premium'] = 'Shopee: kategori ditutup';
        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => 'paketpas', 'targets' => [$this->shopA->id], 'refs' => ['group:'.$this->group->id],
            'overrides' => ['group:'.$this->group->id => ['weight_grams' => 250]],
        ]);

        $item = ListingCopyItem::query()->sole();
        $this->assertSame([ListingCopyItem::STATUS_FAILED, 'Shopee: kategori ditutup'], [$item->status, $item->message]);

        $batch = ListingCopyBatch::query()->sole();
        $this->next()->get(route('admin.channels.studio.show', $batch))->assertOk()
            ->assertJsonPath('data.items.data.0.status_label', 'Gagal')
            ->assertJsonPath('data.batch.failed', 1);

        unset($this->fake->rejectCreate['Kaos Polos Katun Combed 30s Premium']);
        $this->actingAs($this->admin)->post(route('admin.channels.studio.retry', $batch))->assertSessionHasNoErrors();

        $this->assertSame(ListingCopyItem::STATUS_SUCCESS, $item->refresh()->status);
        $this->assertSame(250, Product::where('sku', 'KAOS-Merah-M')->value('weight_grams'), 'berat dari pratinjau disimpan ke data barang');
    }

    public function test_copying_from_store_a_to_store_b_uses_source_details_price_adjustment_and_attribute_names(): void
    {
        $this->listing($this->shopA, 'SRC-1', Product::where('sku', 'KAOS-Merah-M')->first(), 'V1');
        $this->fake->products['SHOP-A|SRC-1'] = new ProductDraft(
            title: 'Kaos Merah Original Toko A',
            description: '<p>Kaos merah</p><p>Bahan katun</p>',
            categoryKey: 'fake:101',
            categoryLabel: 'Kaos',
            images: ['https://cdn.example.com/kaos.jpg'],
            weightGrams: 300,
            dimensions: [20, 15, 3],
            attributes: [['id' => '1', 'name' => 'Merek', 'values' => ['Tanpa Merek'], 'value_ids' => ['11']]],
            brand: null,
            tiers: [['name' => 'Ukuran', 'options' => [['value' => 'M', 'image' => null], ['value' => 'L', 'image' => null]]]],
            skus: [
                ['sku' => 'KAOS-Merah-M', 'options' => ['M'], 'price' => 61000.0, 'stock' => 9, 'product_id' => null, 'image' => null],
                ['sku' => 'TANPA-PASANGAN', 'options' => ['L'], 'price' => 62000.0, 'stock' => 4, 'product_id' => null, 'image' => null],
            ],
        );
        Http::fake(['cdn.example.com/*' => Http::response('jpeg', 200, ['Content-Type' => 'image/jpeg'])]);

        $this->next()->get(route('admin.channels.studio.sources', ['source' => $this->shopA->id]))->assertOk()
            ->assertJsonPath('data.sources.data.0.ref', 'listing:SRC-1');

        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => (string) $this->shopA->id,
            'targets' => [$this->shopB->id],
            'refs' => ['listing:SRC-1'],
            'options' => ['price_adjust' => 10, 'price_round' => 500, 'stock_mode' => 'source'],
        ])->assertSessionHasNoErrors();

        $item = ListingCopyItem::query()->sole();
        $this->assertSame(ListingCopyItem::STATUS_SUCCESS, $item->status, (string) $item->message);

        $request = $this->fake->created[0]['request'];
        $this->assertSame($this->shopB->id, $this->fake->created[0]['account']);
        $this->assertSame('101', $request->categoryId, 'marketplace sama: kategori sumber dipakai langsung');
        $this->assertSame("Kaos merah\nBahan katun", $request->description);
        $this->assertSame([['id' => '1', 'values' => [['id' => '11', 'name' => 'Tanpa Merek']]]], $request->attributes);
        // 61.000 + 10% = 67.100 → dibulatkan ke atas kelipatan 500 = 67.500
        $this->assertSame([67500.0, 68500.0], array_column($request->skus, 'price'));
        $this->assertSame([9, 4], array_column($request->skus, 'stock'));
        $this->assertSame([20, 15, 3], $request->dimensions);
        $this->assertSame(1, count($this->fake->uploads));

        $mapped = ChannelListing::query()->where('channel_account_id', $this->shopB->id)->orderBy('id')->pluck('product_id')->all();
        $this->assertSame([Product::where('sku', 'KAOS-Merah-M')->value('id'), null], $mapped);
        $this->assertSame(0, ListingPublication::query()->count(), 'salinan toko bukan terbitan master');

        // Toko tujuan = toko sumber ditolak.
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => (string) $this->shopA->id, 'targets' => [$this->shopA->id], 'refs' => ['listing:SRC-1'],
        ])->assertSessionHasErrors('targets');
    }

    public function test_changed_master_data_can_be_pushed_to_published_listings(): void
    {
        $this->mapKaos();
        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => 'paketpas', 'targets' => [$this->shopA->id], 'refs' => ['group:'.$this->group->id],
        ]);

        $this->next()->get(route('admin.channels.studio.updates'))->assertOk()->assertJsonPath('data.changedCount', 0);

        $this->group->update(['description' => 'Deskripsi baru yang lebih lengkap untuk kaos polos ini.']);

        $response = $this->next()->get(route('admin.channels.studio.updates'))->assertOk()->assertJsonPath('data.changedCount', 1);
        $publication = $response->json('data.publications.0.id');

        $this->actingAs($this->admin)->post(route('admin.channels.studio.updates.store'), [
            'publications' => [$publication],
            'fields' => ['description', 'title'],
        ])->assertSessionHasNoErrors();

        $this->assertCount(1, $this->fake->updated);
        $this->assertSame('P9000', $this->fake->updated[0]['id']);
        $this->assertSame(['description', 'title'], $this->fake->updated[0]['request']->fields);
        $this->assertStringContainsString('Deskripsi baru', $this->fake->updated[0]['request']->description);
        $this->next()->get(route('admin.channels.studio.updates'))->assertJsonPath('data.changedCount', 0);
    }

    public function test_permissions_module_switch_and_tenant_isolation(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $this->actingAs($staff)->get(route('admin.channels.studio.index'))->assertForbidden();

        $this->next()->get(route('admin.channels.studio.index'))->assertOk()
            ->assertJsonPath('data.accounts.0.supported', true)
            ->assertJsonPath('data.canPublish', true);

        Tenant::query()->whereKey(1)->update(['module_overrides' => ['listing_studio' => false]]);
        $this->actingAs($this->admin)->get(route('admin.channels.studio.index'))->assertStatus(403);
        Tenant::query()->whereKey(1)->update(['module_overrides' => null]);

        $other = $this->makeTenant('klien-b');
        $foreign = $this->as($other, fn () => $this->account('SHOP-X'));
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.channels.studio.store'), [
            'source' => 'paketpas', 'targets' => [$foreign->id], 'refs' => ['group:'.$this->group->id],
        ])->assertSessionHasErrors('targets');
    }
}
