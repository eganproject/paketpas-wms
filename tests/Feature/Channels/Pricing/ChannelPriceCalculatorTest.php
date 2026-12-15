<?php

namespace Tests\Feature\Channels\Pricing;

use App\Channels\Pricing\ChannelPriceCalculator;
use App\Channels\Pricing\PriceQuote;
use App\Models\ChannelPriceOverride;
use App\Models\ChannelPriceRule;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Perhitungan harga per toko: aturan bertingkat, pembulatan, batas bawah. */
class ChannelPriceCalculatorTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private ChannelPriceCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->calculator = app(ChannelPriceCalculator::class);
    }

    private function priced(string $sku, ?float $base, ?float $cost): Product
    {
        $product = $this->product($sku, 0, ['cost' => $cost]);
        $product->forceFill(['base_price' => $base])->save();

        return $product->refresh();
    }

    private function rule(string $scope, array $values): ChannelPriceRule
    {
        return ChannelPriceRule::create(ChannelPriceRule::attributesFor($scope) + $values);
    }

    public function test_without_rules_the_base_price_is_sent_as_is(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 15000, 10000);

        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];

        $this->assertSame(PriceQuote::OK, $quote->status);
        $this->assertSame(15000.0, $quote->price);
        $this->assertSame('15000', $quote->formattedPrice());
        $this->assertSame(PriceQuote::SOURCE_BASE, $quote->source);
    }

    public function test_the_most_specific_rule_wins_and_rounding_is_applied(): void
    {
        $account = $this->account('SHOP-1');
        $other = $this->account('SHOP-2');
        $product = $this->priced('A', 10000, 5000);

        $this->rule('default', ['markup_percent' => 10]);
        $this->rule('channel:fake', ['markup_percent' => 20, 'markup_amount' => 150, 'rounding_step' => 500, 'rounding_mode' => 'up']);
        $this->rule('account:'.$account->id, ['markup_percent' => 5, 'rounding_step' => 1000, 'rounding_mode' => 'down']);

        // Toko 1: 10000 × 1,05 = 10500 → kelipatan 1000 ke bawah = 10000.
        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];
        $this->assertSame(10000.0, $quote->price);
        $this->assertSame('account:'.$account->id, $quote->ruleScope);

        // Toko 2 (tanpa aturan sendiri): 10000 × 1,2 + 150 = 12150 → ke atas 500 = 12500.
        $quote = $this->calculator->forProducts($other, [$product->id])[$product->id];
        $this->assertSame(12500.0, $quote->price);
        $this->assertSame('channel:fake', $quote->ruleScope);
    }

    public function test_nearest_rounding_and_whole_rupiah(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 9999, 1000);
        $this->rule('default', ['markup_percent' => 3.33, 'rounding_step' => 100, 'rounding_mode' => 'nearest']);

        // 9999 × 1,0333 = 10331,97 → terdekat 100 = 10300.
        $this->assertSame(10300.0, $this->calculator->forProducts($account, [$product->id])[$product->id]->price);

        ChannelPriceRule::query()->update(['rounding_step' => 0]);
        // Tanpa pembulatan aturan: IDR tetap dibulatkan ke atas ke rupiah utuh.
        $this->assertSame(10332.0, $this->calculator->forProducts($account, [$product->id])[$product->id]->price);
    }

    public function test_a_store_override_beats_every_rule(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 10000, 5000);
        $this->rule('account:'.$account->id, ['markup_percent' => 50]);
        ChannelPriceOverride::create(['channel_account_id' => $account->id, 'product_id' => $product->id, 'price' => 8888]);

        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];

        $this->assertSame(8888.0, $quote->price);
        $this->assertSame(PriceQuote::SOURCE_OVERRIDE, $quote->source);
    }

    public function test_floor_is_cost_plus_the_most_specific_minimum_margin(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 11000, 10000);

        // Margin bawaan 20% → batas 12000; harga 11000 ditahan.
        $this->rule('default', ['min_margin_percent' => 20]);
        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];
        $this->assertSame(12000.0, $quote->floor);
        $this->assertSame(PriceQuote::BELOW_FLOOR, $quote->status);
        $this->assertFalse($quote->sendable());
        $this->assertStringNotContainsString('10000', $quote->message());

        // Aturan toko tanpa margin ikut bawaan; dengan margin 5% → batas 10500, lolos.
        $this->rule('account:'.$account->id, ['markup_percent' => 0, 'min_margin_percent' => null]);
        $this->assertSame(PriceQuote::BELOW_FLOOR, $this->calculator->forProducts($account, [$product->id])[$product->id]->status);

        ChannelPriceRule::query()->where('scope_key', 'account:'.$account->id)->update(['min_margin_percent' => 5]);
        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];
        $this->assertSame(10500.0, $quote->floor);
        $this->assertSame(PriceQuote::OK, $quote->status);
    }

    public function test_a_price_exactly_at_the_floor_is_allowed_and_cost_alone_is_the_floor_without_margin(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 10000, 10000);

        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];

        $this->assertSame(10000.0, $quote->floor);
        $this->assertSame(PriceQuote::OK, $quote->status);
    }

    public function test_a_discount_rule_cannot_take_a_price_below_cost(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 10000, 9500);
        $this->rule('default', ['markup_percent' => -10]);

        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];

        $this->assertSame(9000.0, $quote->price);
        $this->assertSame(PriceQuote::BELOW_FLOOR, $quote->status);
    }

    public function test_missing_cost_or_price_is_never_sendable(): void
    {
        $account = $this->account();
        $noCost = $this->priced('A', 10000, null);
        $noPrice = $this->priced('B', null, 5000);

        $quotes = $this->calculator->forProducts($account, [$noCost->id, $noPrice->id]);

        $this->assertSame(PriceQuote::NO_COST, $quotes[$noCost->id]->status);
        $this->assertSame(PriceQuote::NO_PRICE, $quotes[$noPrice->id]->status);
        $this->assertFalse($quotes[$noCost->id]->sendable());
        $this->assertFalse($quotes[$noPrice->id]->sendable());
    }

    public function test_bundle_cost_is_the_sum_of_its_components(): void
    {
        $account = $this->account();
        $this->priced('A', null, 3000);
        $this->priced('B', null, 2000);
        $bundle = $this->bundle('PAKET', ['A' => 2, 'B' => 1]);
        $bundle->forceFill(['base_price' => 7500])->save();

        $quote = $this->calculator->forProducts($account, [$bundle->id])[$bundle->id];

        $this->assertSame(8000.0, $quote->cost);
        $this->assertSame(PriceQuote::BELOW_FLOOR, $quote->status);
    }

    public function test_currency_follows_store_region_and_keeps_cents(): void
    {
        $account = $this->account('MY-1', ['region' => 'MY']);
        $product = $this->priced('A', 10.5, 5);
        $this->rule('default', ['markup_percent' => 7]);

        $quote = $this->calculator->forProducts($account, [$product->id])[$product->id];

        $this->assertSame('MYR', $quote->currency);
        $this->assertSame('11.24', $quote->formattedPrice());
    }

    public function test_rules_of_another_tenant_never_apply(): void
    {
        $account = $this->account();
        $product = $this->priced('A', 10000, 1000);
        $tenantB = $this->makeTenant('klien-b');
        $this->as($tenantB, fn () => ChannelPriceRule::create(['scope_key' => 'default', 'markup_percent' => 90]));

        $this->assertSame(10000.0, $this->calculator->forProducts($account, [$product->id])[$product->id]->price);
    }
}
