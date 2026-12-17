<?php

namespace Tests\Feature\Channels\Studio;

use App\Channels\Data\PublishRequest;
use App\Channels\Shopee\ShopeeDriver;
use App\Channels\TiktokShop\TiktokShopDriver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Channels\Shopee\InteractsWithShopee;
use Tests\Feature\Channels\TiktokShop\InteractsWithTiktokShop;
use Tests\TestCase;

/** Bentuk panggilan buat/baca produk & dana cair Shopee dan TikTok Shop. HTTP palsu saja. */
class MarketplaceListingDriversTest extends TestCase
{
    use InteractsWithShopee, InteractsWithTiktokShop {
        InteractsWithShopee::query insteadof InteractsWithTiktokShop;
    }
    use RefreshDatabase;

    private function request(array $overrides = []): PublishRequest
    {
        return new PublishRequest(...$overrides + [
            'title' => 'Kaos Polos Katun Combed 30s',
            'description' => 'Kaos adem',
            'categoryId' => '101',
            'images' => ['IMG-1', 'IMG-2'],
            'weightGrams' => 250,
            'dimensions' => [20, 15, 3],
            'attributes' => [['id' => '7', 'values' => [['id' => '70', 'name' => 'Katun']]], ['id' => '8', 'values' => [['name' => 'Indonesia']]]],
            'brandId' => null,
            'brandName' => null,
            'tiers' => [['name' => 'Warna', 'options' => [['value' => 'Merah', 'image' => 'IMG-M'], ['value' => 'Hitam', 'image' => null]]]],
            'skus' => [
                ['sku' => 'K-M', 'options' => ['Merah'], 'price' => 55000.0, 'stock' => 4],
                ['sku' => 'K-H', 'options' => ['Hitam'], 'price' => 50000.0, 'stock' => 0],
            ],
            'currency' => 'IDR',
        ]);
    }

    public function test_shopee_add_item_then_tier_variation(): void
    {
        $this->setUpShopee();
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/get_channel_list', ['response' => ['logistics_channel_list' => [
            ['logistics_channel_id' => 8003, 'enabled' => true], ['logistics_channel_id' => 8005, 'enabled' => false],
        ]]]);
        $this->shopee('/api/v2/product/add_item', ['response' => ['item_id' => 123456]]);
        $this->shopee('/api/v2/product/init_tier_variation', ['response' => ['model' => [
            ['tier_index' => [1], 'model_id' => 902, 'model_sku' => 'K-H'],
            ['tier_index' => [0], 'model_id' => 901, 'model_sku' => 'K-M'],
        ]]]);

        $result = app(ShopeeDriver::class)->createProduct($account, $this->request());

        $this->assertSame('123456', $result->externalProductId);
        $this->assertSame([0 => '901', 1 => '902'], $result->variants);

        $add = $this->shopeeCalls('/api/v2/product/add_item')[0]->data();
        $this->assertSame(50000, (int) $add['original_price']);
        $this->assertSame(0.25, $add['weight']);
        $this->assertSame([['logistic_id' => 8003, 'enabled' => true]], $add['logistic_info']);
        $this->assertSame(['image_id_list' => ['IMG-1', 'IMG-2']], $add['image']);
        $this->assertSame(['brand_id' => 0, 'original_brand_name' => 'NoBrand'], $add['brand']);
        $this->assertSame([['value_id' => 70]], $add['attribute_list'][0]['attribute_value_list']);
        $this->assertSame([['value_id' => 0, 'original_value_name' => 'Indonesia']], $add['attribute_list'][1]['attribute_value_list']);
        $this->assertSame('NORMAL', $add['item_status']);

        $tier = $this->shopeeCalls('/api/v2/product/init_tier_variation')[0]->data();
        $this->assertSame(['option' => 'Merah', 'image' => ['image_id' => 'IMG-M']], $tier['tier_variation'][0]['option_list'][0]);
        $this->assertSame([0], $tier['model'][0]['tier_index']);
        $this->assertSame([['stock' => 4]], $tier['model'][0]['seller_stock']);
    }

    public function test_shopee_upload_image_and_escrow_payouts(): void
    {
        $this->setUpShopee();
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/media_space/upload_image', ['response' => ['image_info' => ['image_id' => 'sg-11134201-abc']]]);
        $this->shopee('/api/v2/payment/get_escrow_list', ['response' => ['escrow_list' => [
            ['order_sn' => 'SN1', 'payout_amount' => 87650.5, 'escrow_release_time' => 1767225600],
        ], 'more' => false]]);

        $this->assertSame('sg-11134201-abc', app(ShopeeDriver::class)->uploadImage($account, 'jpeg-bytes', 'kaos.jpg'));
        $query = $this->query($this->shopeeCalls('/api/v2/media_space/upload_image')[0]);
        $this->assertArrayNotHasKey('access_token', $query);

        $page = app(ShopeeDriver::class)->fetchPayouts($account, CarbonImmutable::parse('2025-12-25'), CarbonImmutable::parse('2026-01-05'));
        $this->assertSame(['SN1', '87650.50'], [$page->lines[0]->externalOrderId, $page->lines[0]->amount]);
        $this->assertNull($page->nextCursor);
    }

    public function test_shopee_product_detail_reads_variations_and_attributes(): void
    {
        $this->setUpShopee();
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/get_item_base_info', ['response' => ['item_list' => [[
            'item_id' => 55, 'item_name' => 'Kaos', 'description' => 'Deskripsi', 'category_id' => 101, 'weight' => '0.3',
            'dimension' => ['package_length' => 20, 'package_width' => 10, 'package_height' => 2],
            'image' => ['image_url_list' => ['https://cf.shopee.co.id/file/a']],
            'attribute_list' => [['attribute_id' => 7, 'original_attribute_name' => 'Bahan', 'attribute_value_list' => [['value_id' => 70, 'original_value_name' => 'Katun']]]],
            'has_model' => true,
        ]]]]);
        $this->shopee('/api/v2/product/get_model_list', ['response' => [
            'tier_variation' => [['name' => 'Warna', 'option_list' => [['option' => 'Merah', 'image' => ['image_url' => 'https://cf.shopee.co.id/file/m']], ['option' => 'Hitam']]]],
            'model' => [['model_id' => 1, 'tier_index' => [1], 'model_sku' => 'K-H', 'price_info' => [['original_price' => 50000]], 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 3]]]],
        ]]);

        $draft = app(ShopeeDriver::class)->productDetail($account, '55');

        $this->assertSame(['shopee:101', 300, [20, 10, 2]], [$draft->categoryKey, $draft->weightGrams, $draft->dimensions]);
        $this->assertSame(['Hitam'], $draft->skus[0]['options']);
        $this->assertSame([50000.0, 3], [$draft->skus[0]['price'], $draft->skus[0]['stock']]);
        $this->assertSame('https://cf.shopee.co.id/file/m', $draft->tiers[0]['options'][0]['image']);
        $this->assertSame(['Katun'], $draft->attributes[0]['values']);
    }

    public function test_tiktok_create_product_and_attributes(): void
    {
        $this->setUpTiktokShop();
        $account = $this->tiktokAccount();
        $this->tiktok('/product/products', ['product_id' => '17290001', 'skus' => [
            ['id' => 'SKU-B', 'seller_sku' => 'K-H'], ['id' => 'SKU-A', 'seller_sku' => 'K-M'],
        ]]);
        $this->tiktok('/product/categories/101/attributes', ['attributes' => [
            ['id' => '100198', 'name' => 'Bahan', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'values' => [['id' => '1', 'name' => 'Katun']]],
            ['id' => '100000', 'name' => 'Warna', 'type' => 'SALES_PROPERTY'],
        ]]);

        $driver = app(TiktokShopDriver::class);
        $result = $driver->createProduct($account, $this->request(['listed' => false]));

        $this->assertSame(['17290001', [0 => 'SKU-A', 1 => 'SKU-B']], [$result->externalProductId, $result->variants]);
        $body = json_decode($this->tiktokCalls('/product/products')[0]->body(), true);
        $this->assertSame('AS_DRAFT', $body['save_mode']);
        $this->assertSame([['uri' => 'IMG-1'], ['uri' => 'IMG-2']], $body['main_images']);
        $this->assertSame(['value' => '0.250', 'unit' => 'KILOGRAM'], $body['package_weight']);
        $this->assertSame(['amount' => '55000', 'currency' => 'IDR'], $body['skus'][0]['price']);
        $this->assertSame([['warehouse_id' => 'WH-1', 'quantity' => 4]], $body['skus'][0]['inventory']);
        $this->assertSame(['name' => 'Warna', 'value_name' => 'Merah', 'sku_img' => ['uri' => 'IMG-M']], $body['skus'][0]['sales_attributes'][0]);
        $this->assertSame([['id' => '70', 'name' => 'Katun']], $body['product_attributes'][0]['values']);

        $specs = $driver->categoryAttributes($account, '101');
        $this->assertCount(1, $specs);
        $this->assertSame(['100198', true, 'select'], [$specs[0]['id'], $specs[0]['required'], $specs[0]['type']]);
    }
}
