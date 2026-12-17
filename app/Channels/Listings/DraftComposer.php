<?php

namespace App\Channels\Listings;

use App\Channels\ChannelStockCalculator;
use App\Channels\Data\ProductDraft;
use App\Channels\Exceptions\ChannelException;
use App\Channels\Pricing\ChannelPriceCalculator;
use App\Channels\Pricing\PriceQuote;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ListingCategoryMap;
use Illuminate\Support\Str;

/**
 * Menyesuaikan satu ProductDraft untuk satu toko tujuan: kategori & atribut
 * tujuan, harga & stok akhir, batas isian marketplace. Hasilnya dipakai
 * pratinjau (dengan daftar masalah) dan antrean (yang menolak bila masih
 * ada masalah "error").
 *
 * Opsi kiriman:
 *  - price_adjust   persen penyesuaian harga untuk salinan dari toko (−90..500)
 *  - price_round    pembulatan harga ke atas ke kelipatan (0 = tidak)
 *  - stock_mode     paketpas (stok tersedia Paketpas) | source (stok toko sumber) | zero
 *  - listed         true = langsung tayang, false = arsip/draf
 *
 * Isian pratinjau (overrides): title, description, weight_grams, length_cm,
 * width_cm, height_cm.
 */
class DraftComposer
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public function __construct(
        private readonly CategoryCatalog $catalog,
        private readonly ChannelPriceCalculator $prices,
        private readonly ChannelStockCalculator $stocks,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function compose(ProductDraft $draft, ChannelAccount $target, array $options = [], array $overrides = [], bool $paketpasSource = true): array
    {
        $issues = [];
        $add = function (string $level, string $message) use (&$issues) {
            $issues[] = ['level' => $level, 'message' => $message];
        };
        $limits = $this->catalog->driver($target)->listingLimits();

        // ---- judul & deskripsi
        $title = trim((string) ($overrides['title'] ?? $draft->title));
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;

        if ($title === '') {
            $add(self::ERROR, 'Judul produk kosong.');
        } elseif (mb_strlen($title) > $limits['title_max']) {
            $title = rtrim(mb_substr($title, 0, $limits['title_max']));
            $add(self::WARNING, "Judul dipotong menjadi {$limits['title_max']} karakter.");
        }

        if (mb_strlen($title) > 0 && mb_strlen($title) < 20) {
            $add(self::WARNING, 'Judul pendek (kurang dari 20 karakter); marketplace bisa menolak atau menurunkan peringkat.');
        }

        $plain = DescriptionText::plain((string) ($overrides['description'] ?? $draft->description));

        if (mb_strlen($plain) < 20) {
            $add(self::WARNING, 'Deskripsi sangat pendek. Tambahkan bahan, ukuran, dan cara pakai.');
        }

        if (mb_strlen($plain) > $limits['description_max']) {
            $plain = mb_substr($plain, 0, $limits['description_max']);
            $add(self::WARNING, "Deskripsi dipotong menjadi {$limits['description_max']} karakter.");
        }

        $description = ! empty($limits['description_html']) ? DescriptionText::html($plain) : $plain;

        // ---- berat & ukuran
        $weight = (int) ($overrides['weight_grams'] ?? $draft->weightGrams ?? 0);

        if ($weight <= 0) {
            $add(self::ERROR, 'Berat paket belum diisi.');
        }

        $dims = $draft->dimensions;

        if (isset($overrides['length_cm'], $overrides['width_cm'], $overrides['height_cm'])
            && (int) $overrides['length_cm'] > 0 && (int) $overrides['width_cm'] > 0 && (int) $overrides['height_cm'] > 0) {
            $dims = [(int) $overrides['length_cm'], (int) $overrides['width_cm'], (int) $overrides['height_cm']];
        }

        // ---- gambar
        $images = array_values(array_unique($draft->images));

        if ($images === []) {
            $add(self::ERROR, 'Produk belum punya foto.');
        } elseif (count($images) > $limits['images_max']) {
            $images = array_slice($images, 0, $limits['images_max']);
            $add(self::WARNING, "Hanya {$limits['images_max']} foto pertama yang dipakai.");
        }

        // ---- variasi
        if (count($draft->tiers) > $limits['tiers_max']) {
            $add(self::ERROR, 'Produk punya '.count($draft->tiers)." jenis variasi; toko tujuan hanya mendukung {$limits['tiers_max']}.");
        }

        foreach ($draft->tiers as $tier) {
            $seen = [];

            foreach ($tier['options'] as $option) {
                $key = mb_strtolower((string) $option['value']);

                if ($key === '' || isset($seen[$key])) {
                    $add(self::ERROR, "Opsi variasi {$tier['name']} kosong atau ganda.");

                    break;
                }

                $seen[$key] = true;
            }
        }

        // ---- kategori & atribut
        [$categoryId, $categoryName, $attributes] = $this->category($draft, $target, $add);

        // ---- harga & stok
        $skus = $this->skus($draft, $target, $options, $paketpasSource, $add);

        return [
            'title' => $title,
            'description' => $description,
            'description_plain' => $plain,
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'attributes' => $attributes,
            'weight_grams' => $weight,
            'dimensions' => $dims,
            'images' => $images,
            'tiers' => $draft->tiers,
            'skus' => $skus,
            'currency' => $this->prices->currency($target),
            'listed' => (bool) ($options['listed'] ?? true),
            'issues' => $issues,
            'ok' => ! collect($issues)->contains('level', self::ERROR),
        ];
    }

    /** Kunci kategori sumber untuk pemetaan; produk tanpa kategori memakai "paketpas:". */
    public static function sourceKey(ProductDraft $draft): string
    {
        return $draft->categoryKey ?? 'paketpas:';
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: list<array<string, mixed>>}
     */
    private function category(ProductDraft $draft, ChannelAccount $target, callable $add): array
    {
        $sourceKey = self::sourceKey($draft);
        $map = ListingCategoryMap::find($sourceKey, $target->channel);
        $sameChannel = str_starts_with($sourceKey, $target->channel.':');
        $categoryId = $map?->target_category_id ?? ($sameChannel ? Str::after($sourceKey, ':') : null);

        if ($categoryId === null || $categoryId === '') {
            $label = $draft->categoryLabel ?: 'Tanpa kategori';
            $add(self::ERROR, "Kategori \"{$label}\" belum dipetakan ke kategori ".$this->channelLabel($target).'.');

            return [null, null, []];
        }

        $categoryName = $map?->target_category_name;

        try {
            $categoryName ??= $this->catalog->path($target, $categoryId);
            $specs = $this->catalog->attributes($target, $categoryId);
        } catch (ChannelException $e) {
            $add(self::WARNING, 'Atribut kategori tujuan belum bisa dibaca: '.Str::limit($e->getMessage(), 120));
            $specs = [];
        }

        $chosen = collect($map?->attributes ?? [])->keyBy(fn ($a) => (string) ($a['id'] ?? ''));
        $sourceById = $sameChannel ? collect($draft->attributes)->keyBy(fn ($a) => (string) ($a['id'] ?? '')) : collect();
        $sourceByName = collect($draft->attributes)->keyBy(fn ($a) => mb_strtolower(trim((string) ($a['name'] ?? ''))));
        $attributes = [];

        if ($specs === []) {
            foreach ($chosen as $attribute) {
                if (($attribute['values'] ?? []) !== []) {
                    $attributes[] = ['id' => (string) $attribute['id'], 'values' => array_values($attribute['values'])];
                }
            }

            return [$categoryId, $categoryName, $attributes];
        }

        foreach ($specs as $spec) {
            $id = (string) $spec['id'];
            $values = [];

            if (($chosen[$id]['values'] ?? []) !== []) {
                $values = array_values($chosen[$id]['values']);
            } elseif ($source = $sourceById->get($id) ?? $sourceByName->get(mb_strtolower(trim((string) $spec['name'])))) {
                $values = $this->matchValues($spec, $source, $sourceById->has($id));
            }

            if ($values === []) {
                if (! empty($spec['required'])) {
                    $add(self::ERROR, "Atribut wajib \"{$spec['name']}\" belum diisi. Isi di Pemetaan Kategori.");
                }

                continue;
            }

            $attributes[] = ['id' => $id, 'values' => $spec['type'] === 'multi' ? $values : [$values[0]]];
        }

        return [$categoryId, $categoryName, $attributes];
    }

    /**
     * Nilai atribut sumber dalam bentuk atribut tujuan: id nilai bila sama
     * marketplace, cocok nama ke daftar nilai, atau teks bebas bila boleh.
     *
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $source
     * @return list<array{id?: string, name: string}>
     */
    private function matchValues(array $spec, array $source, bool $sameId): array
    {
        $names = array_values((array) ($source['values'] ?? []));
        $ids = array_values((array) ($source['value_ids'] ?? []));
        $allowed = collect($spec['values'] ?? []);
        $out = [];

        foreach ($names as $i => $name) {
            $byId = $sameId && isset($ids[$i]) ? $allowed->firstWhere('id', (string) $ids[$i]) : null;
            $byName = $allowed->first(fn ($v) => mb_strtolower((string) $v['name']) === mb_strtolower((string) $name));
            $match = $byId ?? $byName;

            if ($match) {
                $out[] = ['id' => (string) $match['id'], 'name' => (string) $match['name']];
            } elseif ($allowed->isEmpty() || ! empty($spec['custom'])) {
                $out[] = ['name' => mb_substr((string) $name, 0, 100)];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    private function skus(ProductDraft $draft, ChannelAccount $target, array $options, bool $paketpasSource, callable $add): array
    {
        $productIds = collect($draft->skus)->pluck('product_id')->filter()->unique()->values()->all();
        $quotes = $paketpasSource ? $this->prices->forProducts($target, $productIds) : [];
        $stockMode = (string) ($options['stock_mode'] ?? 'paketpas');
        $stocks = $stockMode === 'paketpas' ? $this->stocks->forListings($target, collect($productIds)->map(
            fn ($id) => (new ChannelListing)->forceFill(['id' => $id, 'product_id' => $id]),
        )) : [];
        $adjust = max(-90, min(500, (float) ($options['price_adjust'] ?? 0)));
        $round = max(0, (int) ($options['price_round'] ?? 0));
        $decimals = ChannelPriceCalculator::decimals($this->prices->currency($target));
        $skuSeen = [];
        $out = [];

        foreach ($draft->skus as $sku) {
            $label = $sku['options'] === [] ? 'Produk' : implode(' / ', $sku['options']);
            $price = null;
            $productId = $sku['product_id'] ?? null;

            if ($paketpasSource && $productId !== null) {
                $quote = $quotes[$productId] ?? null;
                $price = $quote?->price;

                if ($quote?->status === PriceQuote::BELOW_FLOOR) {
                    $add(self::ERROR, "Harga {$label} di bawah batas bawah (HPP + margin minimum). Ubah di halaman Harga.");
                } elseif ($quote?->status === PriceQuote::NO_COST && $price !== null) {
                    $add(self::WARNING, "HPP {$label} kosong, batas bawah harga tidak dicek.");
                }
            } elseif ($sku['price'] !== null) {
                $price = (float) $sku['price'] * (1 + $adjust / 100);
            }

            if ($price !== null && $round > 0) {
                $price = ceil($price / $round) * $round;
            }

            if ($price === null || $price <= 0) {
                $add(self::ERROR, "Harga {$label} belum ada".($paketpasSource ? ' (isi harga dasar di halaman Harga).' : '.'));
            }

            $stock = match ($stockMode) {
                'zero' => 0,
                'source' => $paketpasSource ? (int) ($stocks[$productId] ?? 0) : max(0, (int) ($sku['stock'] ?? 0)),
                default => $productId !== null ? (int) ($stocks[$productId] ?? 0) : 0,
            };

            if ($stockMode === 'paketpas' && $productId === null) {
                $add(self::WARNING, "SKU {$label} belum terhubung ke barang Paketpas; stok dikirim 0.");
            }

            if (filled($sku['sku'] ?? null)) {
                $key = mb_strtolower((string) $sku['sku']);

                if (isset($skuSeen[$key])) {
                    $add(self::ERROR, "SKU {$sku['sku']} dipakai lebih dari satu varian.");
                }

                $skuSeen[$key] = true;
            }

            $out[] = [
                'sku' => filled($sku['sku'] ?? null) ? mb_substr((string) $sku['sku'], 0, 50) : null,
                'options' => array_values($sku['options']),
                'label' => $label,
                'price' => $price === null ? null : round($price, $decimals),
                'stock' => max(0, $stock),
                'product_id' => $productId,
                'image' => $sku['image'] ?? null,
            ];
        }

        return $out;
    }

    private function channelLabel(ChannelAccount $account): string
    {
        return match ($account->channel) {
            'shopee' => 'Shopee',
            'tiktok_shop' => 'TikTok Shop',
            default => ucfirst($account->channel),
        };
    }
}
