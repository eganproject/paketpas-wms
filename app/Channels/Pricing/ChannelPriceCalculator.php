<?php

namespace App\Channels\Pricing;

use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelPriceOverride;
use App\Models\ChannelPriceRule;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Menghitung harga jual per toko:
 *
 *   1. harga tetap toko (channel_price_overrides), bila ada; selain itu
 *   2. harga dasar SKU × (1 + markup %) + markup nominal, lalu dibulatkan,
 *      memakai aturan toko → channel → bawaan tenant (yang paling khusus).
 *   3. Mata uang tanpa sen (IDR, VND) dibulatkan ke atas ke angka bulat.
 *
 * Batas bawah = HPP × (1 + margin minimum %). Margin minimum diambil dari
 * tingkat paling khusus yang mengisinya (kosong = ikut di atasnya, lalu 0).
 * HPP paket (bundle) tanpa HPP sendiri = jumlah HPP komponennya.
 * Harga di bawah batas bawah, atau tanpa HPP, tidak pernah dikirim.
 */
class ChannelPriceCalculator
{
    /** Mata uang tanpa pecahan sen. */
    public const ZERO_DECIMAL = ['IDR', 'VND', 'JPY', 'KRW'];

    public static function decimals(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? 0 : 2;
    }

    public function currency(ChannelAccount $account): string
    {
        $map = (array) config('channels.pricing.currency_by_region', []);
        $region = strtoupper((string) $account->region);

        return strtoupper((string) ($map[$region] ?? config('channels.pricing.default_currency', 'IDR')));
    }

    /**
     * @param  Collection<int, ChannelListing>  $listings  listing yang terpasang
     * @return array<int, PriceQuote> listing id => harga
     */
    public function forListings(ChannelAccount $account, Collection $listings): array
    {
        $byProduct = $this->forProducts($account, $listings->pluck('product_id')->filter()->unique()->values()->all());
        $quotes = [];

        foreach ($listings as $listing) {
            if ($listing->product_id !== null && isset($byProduct[$listing->product_id])) {
                $quotes[$listing->id] = $byProduct[$listing->product_id];
            }
        }

        return $quotes;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, PriceQuote> product id => harga
     */
    public function forProducts(ChannelAccount $account, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $products = Product::query()
            ->whereKey($productIds)
            ->with('bundleComponents.component:id,cost')
            ->get(['id', 'type', 'cost', 'base_price']);

        $overrides = ChannelPriceOverride::query()
            ->where('channel_account_id', $account->id)
            ->whereIn('product_id', $productIds)
            ->pluck('price', 'product_id');

        $rules = $this->rules($account);
        $currency = $this->currency($account);
        $quotes = [];

        foreach ($products as $product) {
            $quotes[$product->id] = $this->quote($product, $overrides[$product->id] ?? null, $rules, $currency);
        }

        return $quotes;
    }

    /**
     * Aturan yang berlaku untuk toko, paling khusus dulu.
     *
     * @return list<ChannelPriceRule>
     */
    public function rules(ChannelAccount $account): array
    {
        $keys = [
            ChannelPriceRule::accountKey($account),
            ChannelPriceRule::channelKey($account->channel),
            ChannelPriceRule::SCOPE_DEFAULT,
        ];

        $rules = ChannelPriceRule::query()->whereIn('scope_key', $keys)->get()->keyBy('scope_key');

        return array_values(array_filter(array_map(fn (string $key) => $rules[$key] ?? null, $keys)));
    }

    /** @param  list<ChannelPriceRule>  $rules  paling khusus dulu */
    public function quote(Product $product, mixed $override, array $rules, string $currency): PriceQuote
    {
        $rule = $rules[0] ?? null;
        $cost = $this->cost($product);
        $margin = 0.0;

        foreach ($rules as $candidate) {
            if ($candidate->min_margin_percent !== null) {
                $margin = (float) $candidate->min_margin_percent;
                break;
            }
        }

        $floor = $cost === null ? null : $this->ceilTo(round($cost * (1 + $margin / 100), 2), $currency);

        if ($override !== null) {
            $price = $this->ceilTo((float) $override, $currency);
            $source = PriceQuote::SOURCE_OVERRIDE;
        } elseif ($product->base_price !== null) {
            $price = $this->apply((float) $product->base_price, $rule, $currency);
            $source = $rule ? PriceQuote::SOURCE_RULE : PriceQuote::SOURCE_BASE;
        } else {
            $price = null;
            $source = PriceQuote::SOURCE_BASE;
        }

        $status = match (true) {
            $price === null || $price <= 0 => PriceQuote::NO_PRICE,
            $floor === null => PriceQuote::NO_COST,
            $price < $floor => PriceQuote::BELOW_FLOOR,
            default => PriceQuote::OK,
        };

        return new PriceQuote(
            productId: $product->id,
            status: $status,
            price: $price !== null && $price > 0 ? $price : null,
            floor: $floor,
            cost: $cost,
            source: $source,
            ruleScope: $source === PriceQuote::SOURCE_RULE ? $rule?->scope_key : null,
            currency: $currency,
        );
    }

    /** Harga dasar setelah markup dan pembulatan aturan. */
    public function apply(float $base, ?ChannelPriceRule $rule, string $currency): float
    {
        if ($rule === null) {
            return $this->ceilTo($base, $currency);
        }

        $price = round($base * (1 + (float) $rule->markup_percent / 100) + (float) $rule->markup_amount, 2);
        $step = (int) $rule->rounding_step;

        if ($step > 0) {
            // round(.., 6): 1000/100 = 9.9999999 tidak boleh jadi 900.
            $units = round($price / $step, 6);
            $price = match ($rule->rounding_mode) {
                'down' => floor($units) * $step,
                'nearest' => round($units) * $step,
                default => ceil($units) * $step,
            };
        }

        return $this->ceilTo($price, $currency);
    }

    /** HPP satuan; paket tanpa HPP sendiri memakai jumlah HPP komponennya. */
    public function cost(Product $product): ?float
    {
        if ($product->cost !== null) {
            return (float) $product->cost;
        }

        if ($product->type !== Product::TYPE_BUNDLE || $product->bundleComponents->isEmpty()) {
            return null;
        }

        $total = 0.0;

        foreach ($product->bundleComponents as $item) {
            if ($item->component?->cost === null) {
                return null;
            }

            $total += (float) $item->component->cost * (int) $item->quantity;
        }

        return round($total, 2);
    }

    /** Bulatkan ke atas ke satuan terkecil mata uang (Rp 1, atau 0,01). */
    private function ceilTo(float $value, string $currency): float
    {
        return self::decimals($currency) === 0
            ? (float) ceil(round($value, 6))
            : ceil(round($value * 100, 6)) / 100;
    }
}
