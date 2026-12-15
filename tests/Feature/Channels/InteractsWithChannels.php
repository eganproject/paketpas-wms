<?php

namespace Tests\Feature\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Channels\Data\CredentialSet;
use App\Channels\Drivers\FakeChannelDriver;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;

trait InteractsWithChannels
{
    protected FakeChannelDriver $fake;

    protected function setUpFakeChannel(): void
    {
        $this->fake = ChannelRegistry::fake();
    }

    protected function makeTenant(string $slug): Tenant
    {
        return Tenant::create(['name' => 'Klien '.$slug, 'slug' => $slug]);
    }

    protected function as(Tenant|int $tenant, callable $callback): mixed
    {
        return app(TenantContext::class)->run($tenant instanceof Tenant ? $tenant->id : $tenant, $callback);
    }

    protected function account(string $shopId = 'SHOP-1', array $attributes = [], array $secrets = []): ChannelAccount
    {
        $account = ChannelAccount::create($attributes + [
            'channel' => 'fake',
            'external_shop_id' => $shopId,
            'name' => 'Toko '.$shopId,
        ]);

        $account->storeCredentials(new CredentialSet($secrets + [
            'access_token' => 'AT-'.$shopId.'-rahasia-sekali',
            'refresh_token' => 'RT-'.$shopId.'-rahasia-sekali',
        ], now()->addHours(4), now()->addDays(30)));

        return $account->refresh();
    }

    protected function product(string $sku, int $stock = 0, array $attributes = []): Product
    {
        $product = Product::create($attributes + ['sku' => $sku, 'name' => 'Barang '.$sku, 'unit' => 'pcs', 'min_stock' => 0]);
        $product->forceFill(['stock' => $stock])->save();

        return $product->refresh();
    }

    /** @param  array<string, int>  $components sku => qty per paket */
    protected function bundle(string $sku, array $components): Product
    {
        $bundle = Product::create(['sku' => $sku, 'name' => 'Paket '.$sku, 'unit' => 'pcs', 'min_stock' => 0, 'type' => Product::TYPE_BUNDLE]);

        foreach ($components as $componentSku => $qty) {
            ProductBundleItem::create([
                'bundle_id' => $bundle->id,
                'component_id' => Product::where('sku', $componentSku)->value('id'),
                'quantity' => $qty,
            ]);
        }

        return $bundle;
    }

    protected function listing(ChannelAccount $account, string $productId, ?Product $product = null, string $variantId = ''): ChannelListing
    {
        return ChannelListing::create([
            'channel_account_id' => $account->id,
            'external_product_id' => $productId,
            'external_variant_id' => $variantId,
            'external_sku' => $product?->sku,
            'title' => 'Listing '.$productId,
            'product_id' => $product?->id,
            'match_type' => $product ? ChannelListing::MATCH_MANUAL : null,
        ]);
    }

    protected function orderData(string $id, string $status = 'to_ship', array $items = [], ?CarbonInterface $updatedAt = null): ChannelOrderData
    {
        return new ChannelOrderData(
            externalOrderId: $id,
            status: $status,
            items: $items ?: [new ChannelOrderItemData(1, 'P-1', '', 'SKU-A', 'Barang A', '10000')],
            buyerName: 'Pembeli',
            totalAmount: '10000',
            orderedAt: now()->subHour(),
            updatedAt: $updatedAt ?? now(),
        );
    }
}
