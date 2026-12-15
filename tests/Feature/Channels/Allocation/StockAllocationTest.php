<?php

namespace Tests\Feature\Channels\Allocation;

use App\Channels\ChannelStockCalculator;
use App\Channels\StockAllocator;
use App\Jobs\Channels\PushChannelStock;
use App\Models\AppSetting;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelStockAllocation;
use App\Models\Product;
use App\Models\ProductBundleItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Alokasi stok per toko: jatah persen/tetap, pemotongan sebanding, aturan
 * sisa, paket lewat jatah komponen, dan tidak pernah oversell.
 */
class StockAllocationTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private ChannelAccount $a;

    private ChannelAccount $b;

    private ChannelAccount $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        // Kirim stok & tarik dana hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);
        $this->a = $this->account('SHOP-A', ['stock_push_enabled' => true]);
        $this->b = $this->account('SHOP-B', ['stock_push_enabled' => true]);
        $this->c = $this->account('SHOP-C', ['stock_push_enabled' => true]);
    }

    private function offered(ChannelAccount $account, Product $product): int
    {
        $listing = ChannelListing::query()->where('channel_account_id', $account->id)->where('product_id', $product->id)->first()
            ?? $this->listing($account, 'P-'.$account->id.'-'.$product->sku, $product);

        return app(ChannelStockCalculator::class)->forListings($account->refresh(), collect([$listing]))[$listing->id] ?? 0;
    }

    private function offeredByAll(Product $product): array
    {
        return array_map(fn (ChannelAccount $acc) => $this->offered($acc, $product), [$this->a, $this->b, $this->c]);
    }

    public function test_without_any_allocation_every_shop_sees_the_full_available_stock(): void
    {
        $p = $this->product('SKU-1', 10);

        $this->assertSame([10, 10, 10], $this->offeredByAll($p));
    }

    public function test_percent_and_fixed_shares_and_shared_remainder(): void
    {
        $p = $this->product('SKU-1', 100);
        $this->a->update(['stock_allocation_mode' => 'percent', 'stock_allocation_value' => 30]);
        $this->b->update(['stock_allocation_mode' => 'fixed', 'stock_allocation_value' => 20]);

        // Sisa 50 dipakai bersama oleh toko tanpa jatah (bawaan).
        $this->assertSame([30, 20, 50], $this->offeredByAll($p));
    }

    public function test_requests_above_available_are_scaled_down_and_never_exceed_stock(): void
    {
        $p = $this->product('SKU-1', 10);
        $this->a->update(['stock_allocation_mode' => 'percent', 'stock_allocation_value' => 80]);
        $this->b->update(['stock_allocation_mode' => 'fixed', 'stock_allocation_value' => 12]);
        $this->c->update(['stock_allocation_mode' => 'fixed', 'stock_allocation_value' => 8]);

        $offered = $this->offeredByAll($p);
        // Permintaan 8 + 12 + 8 = 28 > 10: dipotong sebanding (bulat ke bawah).
        $this->assertSame([2, 4, 2], $offered);
        $this->assertLessThanOrEqual(10, array_sum($offered));
    }

    public function test_split_remainder_never_oversells_and_hold_offers_nothing(): void
    {
        $p = $this->product('SKU-1', 11);
        $this->a->update(['stock_allocation_mode' => 'fixed', 'stock_allocation_value' => 4]);

        AppSetting::put(StockAllocator::SETTING, StockAllocator::REMAINDER_SPLIT);
        $this->assertSame([4, 4, 3], $this->offeredByAll($p));

        AppSetting::put(StockAllocator::SETTING, StockAllocator::REMAINDER_HOLD);
        $this->assertSame([4, 0, 0], $this->offeredByAll($p));
    }

    public function test_total_offered_never_exceeds_available_under_split_for_many_combinations(): void
    {
        AppSetting::put(StockAllocator::SETTING, StockAllocator::REMAINDER_SPLIT);
        $allocator = app(StockAllocator::class);
        $accounts = collect([$this->a, $this->b, $this->c]);

        foreach ([0, 1, 7, 10, 99, 1000] as $available) {
            foreach ([[null, null], ['percent', 50], ['percent', 100], ['fixed', 3], ['fixed', 5000]] as [$modeA, $valueA]) {
                foreach ([[null, null], ['percent', 70], ['fixed', 9]] as [$modeB, $valueB]) {
                    $this->a->forceFill(['stock_allocation_mode' => $modeA, 'stock_allocation_value' => $valueA]);
                    $this->b->forceFill(['stock_allocation_mode' => $modeB, 'stock_allocation_value' => $valueB]);
                    $shares = $allocator->split($available, $accounts, collect(), StockAllocator::REMAINDER_SPLIT);

                    $this->assertLessThanOrEqual($available, array_sum($shares), "tersedia {$available}");
                    $this->assertGreaterThanOrEqual(0, min($shares));
                }
            }
        }
    }

    public function test_per_sku_override_wins_over_the_shop_default(): void
    {
        $p = $this->product('SKU-1', 100);
        $q = $this->product('SKU-2', 100);
        $this->a->update(['stock_allocation_mode' => 'percent', 'stock_allocation_value' => 10]);
        ChannelStockAllocation::create(['channel_account_id' => $this->a->id, 'product_id' => $p->id, 'mode' => 'fixed', 'value' => 60]);

        $this->assertSame(60, $this->offered($this->a, $p));
        $this->assertSame(10, $this->offered($this->a, $q));
    }

    public function test_bundles_follow_the_shop_share_of_their_components(): void
    {
        $this->product('KOMP-1', 10);
        $this->product('KOMP-2', 30);
        $bundle = $this->bundle('PAKET', ['KOMP-1' => 1, 'KOMP-2' => 3]);
        $this->a->update(['stock_allocation_mode' => 'percent', 'stock_allocation_value' => 50]);
        AppSetting::put(StockAllocator::SETTING, StockAllocator::REMAINDER_SPLIT);

        // Toko A: 5 KOMP-1, 15 KOMP-2 => 5 paket. Sisa dibagi B & C.
        $this->assertSame(5, $this->offered($this->a, $bundle));
        // Sisa 5 KOMP-1 & 15 KOMP-2 dibagi rata: B 3 & 8 => 2 paket, C 2 & 7 => 2 paket.
        $this->assertSame(2, $this->offered($this->b, $bundle));
        $this->assertSame(2, $this->offered($this->c, $bundle));
    }

    public function test_shops_with_stock_push_off_are_not_part_of_the_split(): void
    {
        $p = $this->product('SKU-1', 10);
        $this->c->update(['stock_push_enabled' => false]);
        AppSetting::put(StockAllocator::SETTING, StockAllocator::REMAINDER_SPLIT);

        $this->assertSame([5, 5], [$this->offered($this->a, $p), $this->offered($this->b, $p)]);
    }

    public function test_allocations_are_isolated_per_tenant(): void
    {
        $p = $this->product('SKU-1', 100);
        ChannelStockAllocation::create(['channel_account_id' => $this->a->id, 'product_id' => $p->id, 'mode' => 'fixed', 'value' => 7]);

        $tenantB = $this->makeTenant('klien-b');
        [$shopB, $productB] = $this->as($tenantB, fn () => [
            $this->account('SHOP-X', ['stock_push_enabled' => true]),
            $this->product('SKU-1', 100),
        ]);

        $this->as($tenantB, function () use ($shopB, $productB) {
            $this->assertSame(0, ChannelStockAllocation::count());
            $this->assertSame(100, $this->offered($shopB, $productB));

            // Toko klien lain tidak bisa dipakai sebagai referensi jatah.
            $this->expectException(\Throwable::class);
            ChannelStockAllocation::create(['channel_account_id' => $this->a->id, 'product_id' => $productB->id, 'mode' => 'fixed', 'value' => 1]);
        });
    }

    public function test_recipe_change_and_component_stock_change_repush_the_bundle(): void
    {
        $this->product('KOMP-1', 10);
        $bundle = $this->bundle('PAKET', ['KOMP-1' => 2]);
        $this->listing($this->a, 'P-PAKET', $bundle);

        Queue::fake();
        ProductBundleItem::where('bundle_id', $bundle->id)->first()->update(['quantity' => 3]);
        Queue::assertPushed(PushChannelStock::class, fn ($job) => $job->accountId === $this->a->id);

        Queue::fake();
        Product::where('sku', 'KOMP-1')->first()->forceFill(['stock' => 4])->save();
        Queue::assertPushed(PushChannelStock::class, fn ($job) => $job->accountId === $this->a->id);
    }

    public function test_bundle_listing_pushes_the_computed_bundle_stock(): void
    {
        $this->product('KOMP-1', 10);
        $this->product('KOMP-2', 9);
        $bundle = $this->bundle('PAKET', ['KOMP-1' => 2, 'KOMP-2' => 3]);
        $listing = $this->listing($this->a, 'P-PAKET', $bundle);

        (new PushChannelStock(1, $this->a->id))->handle();

        $this->assertSame(3, $listing->refresh()->stock_pushed);
        $this->assertSame(3, $this->fake->stockPushes[0]['updates'][0]->quantity);
    }
}
