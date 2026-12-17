<?php

namespace App\Channels\Listings;

use App\Channels\Data\ProductDraft;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ListingPublication;
use App\Models\Product;
use App\Models\ProductGroup;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Daftar produk sumber dan bentuk netralnya (ProductDraft).
 *
 * Ref sumber:
 *  - group:{id}     produk induk Paketpas beserta varian aktifnya
 *  - product:{id}   barang Paketpas tanpa induk (termasuk paket/bundling)
 *  - listing:{id}   produk toko sumber (id produk marketplace)
 *  - publication:{id}  produk toko yang dulu diterbitkan dari Paketpas
 */
class DraftFactory
{
    public function __construct(private readonly CategoryCatalog $catalog) {}

    /**
     * Produk Paketpas, satu baris per induk atau barang tanpa induk.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paketpasSources(?string $search, int $perPage = 20): LengthAwarePaginator
    {
        $page = Product::query()
            ->where('is_active', true)
            ->search($search)
            ->selectRaw('MIN(id) as id, product_group_id, COUNT(*) as variant_count')
            ->groupBy('product_group_id')
            ->groupByRaw('CASE WHEN product_group_id IS NULL THEN id ELSE 0 END')
            ->orderByRaw('MIN(id) DESC')
            ->paginate($perPage)
            ->withQueryString();

        $rows = collect($page->items());
        $groups = ProductGroup::query()->whereKey($rows->pluck('product_group_id')->filter())->get()->keyBy('id');
        $products = Product::query()->whereKey($rows->pluck('id'))->get()->keyBy('id');
        $refs = $rows->map(fn ($row) => $row->product_group_id ? 'group:'.$row->product_group_id : 'product:'.$row->id);
        $published = ListingPublication::query()->whereIn('source_ref', $refs)->with('account:id,name,channel')->get()->groupBy('source_ref');
        $prices = Product::query()
            ->whereIn('product_group_id', $groups->keys())
            ->where('is_active', true)
            ->selectRaw('product_group_id, MIN(base_price) as min_price, MAX(base_price) as max_price, MAX(weight_grams) as weight')
            ->groupBy('product_group_id')
            ->get()
            ->keyBy('product_group_id');

        return $page->setCollection($rows->map(function ($row) use ($groups, $products, $published, $prices) {
            $product = $products->get($row->id);
            $group = $row->product_group_id ? $groups->get($row->product_group_id) : null;
            $ref = $group ? 'group:'.$group->id : 'product:'.$row->id;
            $price = $group ? $prices->get($group->id) : null;

            return [
                'ref' => $ref,
                'title' => $group?->name ?? $product?->name,
                'sku' => $group ? null : $product?->sku,
                'category' => $group?->category ?? $product?->category,
                'variant_count' => $group ? (int) $row->variant_count : 0,
                'image_url' => $group?->imageUrl() ?? $product?->image_url,
                'min_price' => $group ? $price?->min_price : $product?->base_price,
                'max_price' => $group ? $price?->max_price : $product?->base_price,
                'has_weight' => (bool) ($group ? $price?->weight : $product?->weight_grams),
                'published_to' => $published->get($ref, collect())->map(fn (ListingPublication $p) => [
                    'account_id' => $p->channel_account_id,
                    'account' => $p->account?->name,
                    'external_product_id' => $p->external_product_id,
                ])->values()->all(),
            ];
        }));
    }

    /**
     * Produk toko sumber dari katalog yang sudah ditarik (tanpa memanggil
     * marketplace), satu baris per produk.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function accountSources(ChannelAccount $account, ?string $search, int $perPage = 20): LengthAwarePaginator
    {
        $page = ChannelListing::query()
            ->where('channel_account_id', $account->id)
            ->whereNull('removed_at')
            ->when($search, fn (Builder $q, string $term) => $q->where(fn (Builder $q) => $q
                ->whereLike('title', "%{$term}%")
                ->orWhereLike('external_sku', "%{$term}%")
                ->orWhere('external_product_id', $term)))
            ->selectRaw('external_product_id, MIN(title) as title, COUNT(*) as variant_count, MIN(image_url) as image_url,
                MIN(channel_price) as min_price, MAX(channel_price) as max_price, SUM(channel_stock) as stock,
                SUM(CASE WHEN product_id IS NULL THEN 0 ELSE 1 END) as mapped, MIN(external_sku) as sku')
            ->groupBy('external_product_id')
            ->orderByRaw('MIN(title)')
            ->paginate($perPage)
            ->withQueryString();

        return $page->setCollection(collect($page->items())->map(fn ($row) => [
            'ref' => 'listing:'.$row->external_product_id,
            'title' => $row->title,
            'sku' => (int) $row->variant_count === 1 ? $row->sku : null,
            'category' => null,
            'variant_count' => (int) $row->variant_count > 1 ? (int) $row->variant_count : 0,
            'image_url' => $row->image_url,
            'min_price' => $row->min_price,
            'max_price' => $row->max_price,
            'stock' => $row->stock === null ? null : (int) $row->stock,
            'mapped' => (int) $row->mapped,
            'has_weight' => null,
            'published_to' => [],
        ]));
    }

    /** Judul singkat ref untuk log, tanpa memanggil marketplace. */
    public function label(string $ref, ?ChannelAccount $source = null): string
    {
        [$type, $id] = array_pad(explode(':', $ref, 2), 2, '');

        return (string) match ($type) {
            'group' => ProductGroup::query()->whereKey((int) $id)->value('name'),
            'product' => Product::query()->whereKey((int) $id)->value('name'),
            'listing' => $source ? ChannelListing::query()->where('channel_account_id', $source->id)->where('external_product_id', $id)->value('title') : null,
            'publication' => ListingPublication::query()->whereKey((int) $id)->value('title'),
            default => null,
        } ?: $ref;
    }

    /**
     * Bentuk netral satu ref. Produk toko sumber dibaca dari marketplace
     * (judul, deskripsi, foto, variasi lengkap).
     */
    public function make(string $ref, ?ChannelAccount $source = null): ProductDraft
    {
        [$type, $id] = array_pad(explode(':', $ref, 2), 2, '');

        return match ($type) {
            'group' => $this->fromGroup(ProductGroup::query()->with('variants')->findOrFail((int) $id)),
            'product' => $this->fromProduct(Product::query()->findOrFail((int) $id)),
            'listing' => $this->fromListing($source ?? throw new ChannelPermanentError('Toko sumber tidak diketahui.'), $id),
            'publication' => $this->make(ListingPublication::query()->findOrFail((int) $id)->source_ref),
            default => throw new ChannelPermanentError("Sumber {$ref} tidak dikenal."),
        };
    }

    public function fromGroup(ProductGroup $group): ProductDraft
    {
        /** @var Collection<int, Product> $variants */
        $variants = $group->variants->where('is_active', true)->values();

        if ($variants->isEmpty()) {
            throw new ChannelPermanentError("Produk {$group->name} tidak punya varian aktif.");
        }

        $tierValues = array_values(array_filter([
            $this->tierValues($group, 1),
            $group->hasSecondOption() ? $this->tierValues($group, 2) : null,
        ]));
        $tiers = [];

        if (filled($group->option1_name)) {
            $tiers[] = [
                'name' => (string) $group->option1_name,
                'options' => array_map(fn ($value) => [
                    'value' => $value,
                    'image' => ($path = $this->optionImage($group, $value)) ? ImageFetcher::local($path) : null,
                ], $tierValues[0] ?? []),
            ];
        }

        if ($group->hasSecondOption()) {
            $tiers[] = [
                'name' => (string) $group->option2_name,
                'options' => array_map(fn ($value) => ['value' => $value, 'image' => null], $tierValues[1] ?? []),
            ];
        }

        $images = array_values(array_unique(array_filter([
            $group->image_path,
            ...$variants->pluck('image_path')->all(),
            ...collect($group->options['option1'] ?? [])->pluck('image_path')->all(),
        ])));

        $dimensioned = $variants->first(fn (Product $p) => $p->length_cm && $p->width_cm && $p->height_cm);

        return new ProductDraft(
            title: (string) $group->name,
            description: (string) ($group->description ?: $group->name),
            categoryKey: filled($group->category) ? 'paketpas:'.mb_strtolower(trim((string) $group->category)) : null,
            categoryLabel: filled($group->category) ? (string) $group->category : null,
            images: array_map(fn ($path) => ImageFetcher::local($path), $images),
            weightGrams: $variants->max('weight_grams') ?: null,
            dimensions: $dimensioned ? [(int) $dimensioned->length_cm, (int) $dimensioned->width_cm, (int) $dimensioned->height_cm] : null,
            attributes: [],
            brand: null,
            tiers: $tiers === [] ? [] : $tiers,
            skus: $variants->map(fn (Product $p) => [
                'sku' => $p->sku,
                'options' => $tiers === [] ? [] : array_values(array_filter([
                    trim((string) $p->option1),
                    $group->hasSecondOption() ? trim((string) $p->option2) : null,
                ], fn ($v) => $v !== null)),
                'price' => $p->base_price !== null ? (float) $p->base_price : null,
                'stock' => null,
                'product_id' => $p->id,
                'image' => $p->image_path ? ImageFetcher::local($p->image_path) : null,
            ])->all(),
        );
    }

    public function fromProduct(Product $product): ProductDraft
    {
        if ($product->product_group_id) {
            return $this->fromGroup(ProductGroup::query()->with('variants')->findOrFail($product->product_group_id));
        }

        return new ProductDraft(
            title: (string) $product->name,
            description: (string) ($product->description ?: $product->name),
            categoryKey: filled($product->category) ? 'paketpas:'.mb_strtolower(trim((string) $product->category)) : null,
            categoryLabel: filled($product->category) ? (string) $product->category : null,
            images: $product->image_path ? [ImageFetcher::local($product->image_path)] : [],
            weightGrams: $product->weight_grams ?: null,
            dimensions: $product->length_cm && $product->width_cm && $product->height_cm
                ? [(int) $product->length_cm, (int) $product->width_cm, (int) $product->height_cm]
                : null,
            attributes: [],
            brand: null,
            tiers: [],
            skus: [[
                'sku' => $product->sku,
                'options' => [],
                'price' => $product->base_price !== null ? (float) $product->base_price : null,
                'stock' => null,
                'product_id' => $product->id,
                'image' => null,
            ]],
        );
    }

    /** Produk toko sumber, SKU-nya dipasangkan ke barang Paketpas bila diketahui. */
    public function fromListing(ChannelAccount $source, string $externalProductId): ProductDraft
    {
        // Detail produk toko sumber diingat 1 jam: pratinjau dan antrean
        // tidak membaca produk yang sama dua kali dari marketplace.
        $key = 'listing-studio:draft:'.$source->id.':'.sha1($externalProductId);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            $draft = ProductDraft::fromArray($cached);
        } else {
            $draft = $this->catalog->driver($source)->productDetail($source, $externalProductId);
            Cache::put($key, $draft->toArray(), now()->addHour());
        }

        return $this->withMapping($source, $draft, $externalProductId);
    }

    /** Pasangkan SKU produk toko sumber ke barang Paketpas (lewat Pemetaan SKU, lalu SKU sama). */
    public function withMapping(ChannelAccount $source, ProductDraft $draft, string $externalProductId): ProductDraft
    {
        $mapped = ChannelListing::query()
            ->where('channel_account_id', $source->id)
            ->where('external_product_id', $externalProductId)
            ->whereNotNull('product_id')
            ->get(['external_sku', 'variant_name', 'product_id']);
        $bySku = Product::query()->whereIn('sku', collect($draft->skus)->pluck('sku')->filter()->unique()->values())->pluck('id', 'sku');

        foreach ($draft->skus as $i => $sku) {
            $listing = $mapped->first(fn ($l) => filled($sku['sku']) && $l->external_sku === $sku['sku'])
                ?? ($sku['options'] !== [] ? $mapped->first(fn ($l) => $l->variant_name === implode(', ', $sku['options'])) : null)
                ?? ($draft->skus !== [] && count($draft->skus) === 1 ? $mapped->first() : null);

            $draft->skus[$i]['product_id'] = $listing?->product_id ?? ($sku['sku'] ? $bySku->get($sku['sku']) : null);
        }

        return $draft;
    }

    /** Sidik isi master untuk mendeteksi "berubah sejak terbit". */
    public static function contentHash(ProductDraft $draft): string
    {
        return hash('sha256', json_encode([
            $draft->title,
            $draft->description,
            $draft->images,
            $draft->weightGrams,
            $draft->dimensions,
        ], JSON_UNESCAPED_UNICODE));
    }

    /** @return list<string> */
    private function tierValues(ProductGroup $group, int $tier): array
    {
        return $group->optionValues($tier);
    }

    private function optionImage(ProductGroup $group, string $value): ?string
    {
        foreach ($group->options['option1'] ?? [] as $option) {
            if (mb_strtolower(trim((string) ($option['value'] ?? ''))) === mb_strtolower($value) && filled($option['image_path'] ?? null)) {
                return $option['image_path'];
            }
        }

        return null;
    }
}
