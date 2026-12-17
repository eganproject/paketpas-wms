<?php

namespace App\Channels\TiktokShop;

use App\Channels\Data\ProductDraft;
use App\Channels\Data\PublishRequest;
use App\Channels\Data\PublishResult;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Listings\DescriptionText;
use App\Models\ChannelAccount;

/**
 * Membuat, membaca, dan memperbarui produk TikTok Shop (Product API 202309)
 * untuk Salin & Terbitkan Produk. Nama kolom dari dokumentasi Partner
 * Center, belum diuji ke API sungguhan (docs/SALIN-PRODUK.md).
 *
 *  - kategori   GET  /product/categories
 *  - atribut    GET  /product/categories/{id}/attributes (PRODUCT_PROPERTY)
 *  - gambar     POST /product/images/upload (multipart "data") → uri
 *  - buat       POST /product/products
 *  - baca       GET  /product/products/{id}
 *  - perbarui   POST /product/products/{id}/partial_edit
 */
class TiktokShopListings
{
    public const LIMITS = [
        'title_max' => 255,
        'description_max' => 10000,
        'images_max' => 9,
        'tiers_max' => 3,
    ];

    public function __construct(private readonly TiktokShopDriver $driver) {}

    /** @return list<array{id: string, parent_id: ?string, name: string, leaf: bool}> */
    public function categories(ChannelAccount $account): array
    {
        $out = [];

        foreach ($this->driver->get($account, '/product/categories')['categories'] ?? [] as $row) {
            if (! is_array($row) || blank($row['id'] ?? null)) {
                continue;
            }

            $parent = (string) ($row['parent_id'] ?? '');
            $out[] = [
                'id' => (string) $row['id'],
                'parent_id' => $parent !== '' && $parent !== '0' ? $parent : null,
                'name' => (string) ($row['local_name'] ?? $row['name'] ?? $row['id']),
                'leaf' => ! empty($row['is_leaf']),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function categoryAttributes(ChannelAccount $account, string $categoryId): array
    {
        $rows = $this->driver->get($account, '/product/categories/'.rawurlencode($categoryId).'/attributes')['attributes'] ?? [];
        $out = [];

        foreach ($rows as $row) {
            if (! is_array($row) || blank($row['id'] ?? null) || ($row['type'] ?? 'PRODUCT_PROPERTY') !== 'PRODUCT_PROPERTY') {
                continue;
            }

            $values = [];

            foreach ((array) ($row['values'] ?? []) as $value) {
                if (is_array($value) && filled($value['id'] ?? null)) {
                    $values[] = ['id' => (string) $value['id'], 'name' => (string) ($value['name'] ?? $value['id'])];
                }
            }

            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? $row['id']),
                // Dokumentasi 202309 menulis "is_requried" (salah eja).
                'required' => ! empty($row['is_requried'] ?? $row['is_required'] ?? false),
                'type' => ! empty($row['is_multiple_selection']) ? 'multi' : ($values !== [] ? 'select' : 'text'),
                'custom' => ! empty($row['is_customizable']) || $values === [],
                'values' => $values,
                'units' => [],
            ];
        }

        return $out;
    }

    public function productDetail(ChannelAccount $account, string $productId): ProductDraft
    {
        $product = $this->driver->get($account, '/product/products/'.rawurlencode($productId));

        if (blank($product['id'] ?? null) && blank($product['title'] ?? null)) {
            throw new ChannelPermanentError("Produk TikTok Shop {$productId} tidak ditemukan di toko sumber.");
        }

        $leaf = null;

        foreach ((array) ($product['category_chains'] ?? []) as $chain) {
            if (is_array($chain) && ! empty($chain['is_leaf'])) {
                $leaf = $chain;
            }
        }

        $images = [];

        foreach ((array) ($product['main_images'] ?? []) as $image) {
            $url = is_array($image) ? ($image['urls'][0] ?? $image['url'] ?? null) : null;

            if (is_string($url) && str_starts_with($url, 'https://')) {
                $images[] = $url;
            }
        }

        $attributes = [];

        foreach ((array) ($product['product_attributes'] ?? []) as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }

            $values = array_values(array_filter((array) ($attribute['values'] ?? []), 'is_array'));
            $attributes[] = [
                'id' => (string) ($attribute['id'] ?? ''),
                'name' => (string) ($attribute['name'] ?? ''),
                'values' => array_values(array_filter(array_map(fn ($v) => trim((string) ($v['name'] ?? '')), $values))),
                'value_ids' => array_values(array_filter(array_map(fn ($v) => (string) ($v['id'] ?? ''), $values))),
            ];
        }

        $tierNames = [];
        $tierOptions = [];
        $skus = [];

        foreach ((array) ($product['skus'] ?? []) as $sku) {
            if (! is_array($sku)) {
                continue;
            }

            $options = [];
            $image = null;

            foreach (array_values(array_filter((array) ($sku['sales_attributes'] ?? []), 'is_array')) as $tier => $attribute) {
                $name = (string) ($attribute['name'] ?? 'Variasi '.($tier + 1));
                $value = (string) ($attribute['value_name'] ?? '');
                $tierNames[$tier] ??= $name;
                $options[] = $value;
                $url = $attribute['sku_img']['urls'][0] ?? null;
                $image ??= is_string($url) && str_starts_with($url, 'https://') ? $url : null;

                if (! isset($tierOptions[$tier][$value])) {
                    $tierOptions[$tier][$value] = ['value' => $value, 'image' => $tier === 0 ? $image : null];
                }
            }

            $price = $sku['price']['tax_exclusive_price'] ?? $sku['price']['sale_price'] ?? $sku['price']['amount'] ?? null;
            $stock = isset($sku['inventory']) && is_array($sku['inventory'])
                ? array_sum(array_map(fn ($row) => (int) ($row['quantity'] ?? 0), $sku['inventory']))
                : null;

            $skus[] = [
                'sku' => filled($sku['seller_sku'] ?? null) ? (string) $sku['seller_sku'] : null,
                'options' => $options,
                'price' => is_numeric($price) ? (float) $price : null,
                'stock' => $stock,
                'product_id' => null,
                'image' => $image,
            ];
        }

        $tiers = [];

        foreach ($tierNames as $tier => $name) {
            $tiers[] = ['name' => $name, 'options' => array_values($tierOptions[$tier] ?? [])];
        }

        $weight = $product['package_weight'] ?? [];
        $grams = is_numeric($weight['value'] ?? null)
            ? (int) round((float) $weight['value'] * match (strtoupper((string) ($weight['unit'] ?? 'KILOGRAM'))) {
                'GRAM' => 1,
                'POUND' => 453.592,
                default => 1000,
            })
            : null;
        $dims = $product['package_dimensions'] ?? [];
        $factor = strtoupper((string) ($dims['unit'] ?? 'CENTIMETER')) === 'INCH' ? 2.54 : 1;
        $dimensions = isset($dims['length'], $dims['width'], $dims['height'])
            ? [(int) round($dims['length'] * $factor), (int) round($dims['width'] * $factor), (int) round($dims['height'] * $factor)]
            : null;

        return new ProductDraft(
            title: (string) ($product['title'] ?? ''),
            description: DescriptionText::plain((string) ($product['description'] ?? '')),
            categoryKey: $leaf ? 'tiktok_shop:'.$leaf['id'] : null,
            categoryLabel: $leaf ? (string) ($leaf['local_name'] ?? 'TikTok #'.$leaf['id']) : null,
            images: $images,
            weightGrams: $grams,
            dimensions: $dimensions,
            attributes: $attributes,
            brand: filled($product['brand']['name'] ?? null) ? (string) $product['brand']['name'] : null,
            tiers: $tiers,
            skus: $skus,
        );
    }

    public function uploadImage(ChannelAccount $account, string $contents, string $filename): string
    {
        $data = $this->driver->upload($account, '/product/images/upload', 'data', $contents, $filename, ['use_case' => 'MAIN_IMAGE']);

        if (! filled($data['uri'] ?? null)) {
            throw new ChannelPermanentError('TikTok Shop tidak mengembalikan uri untuk gambar '.$filename.'.');
        }

        return (string) $data['uri'];
    }

    public function createProduct(ChannelAccount $account, PublishRequest $request): PublishResult
    {
        if (count($request->tiers) > self::LIMITS['tiers_max']) {
            throw new ChannelPermanentError('TikTok Shop hanya mendukung 3 jenis variasi.');
        }

        $warehouseId = $this->driver->warehouseId($account);
        $tierImages = [];

        foreach ($request->tiers[0]['options'] ?? [] as $option) {
            if (filled($option['image'] ?? null)) {
                $tierImages[$option['value']] = $option['image'];
            }
        }

        $body = array_filter([
            'save_mode' => $request->listed ? 'LISTING' : 'AS_DRAFT',
            'title' => $request->title,
            'description' => $request->description,
            'category_id' => $request->categoryId,
            'brand_id' => $request->brandId,
            'main_images' => array_map(fn ($uri) => ['uri' => $uri], array_values($request->images)),
            'package_weight' => ['value' => number_format($request->weightGrams / 1000, 3, '.', ''), 'unit' => 'KILOGRAM'],
            'package_dimensions' => $request->dimensions ? [
                'length' => (string) $request->dimensions[0],
                'width' => (string) $request->dimensions[1],
                'height' => (string) $request->dimensions[2],
                'unit' => 'CENTIMETER',
            ] : null,
            'product_attributes' => $request->attributes === [] ? null : array_map(fn ($attribute) => [
                'id' => (string) $attribute['id'],
                'values' => array_map(fn ($value) => array_filter([
                    'id' => filled($value['id'] ?? null) ? (string) $value['id'] : null,
                    'name' => (string) $value['name'],
                ]), $attribute['values']),
            ], $request->attributes),
            'skus' => array_map(fn ($sku) => array_filter([
                'seller_sku' => $sku['sku'] ?? null,
                'price' => ['amount' => (string) $sku['price'], 'currency' => $request->currency],
                'inventory' => [array_filter(['warehouse_id' => $warehouseId, 'quantity' => max(0, (int) $sku['stock'])], fn ($v) => $v !== null)],
                'sales_attributes' => $request->tiers === [] ? null : array_map(fn ($value, $tier) => array_filter([
                    'name' => (string) $request->tiers[$tier]['name'],
                    'value_name' => (string) $value,
                    'sku_img' => $tier === 0 && isset($tierImages[$value]) ? ['uri' => $tierImages[$value]] : null,
                ]), $sku['options'], array_keys($sku['options'])),
            ], fn ($v) => $v !== null), $request->skus),
        ], fn ($value) => $value !== null);

        $data = $this->driver->post($account, '/product/products', $body);
        $productId = (string) ($data['product_id'] ?? '');

        if ($productId === '') {
            throw new ChannelPermanentError('TikTok Shop tidak mengembalikan product_id.');
        }

        $variants = [];
        $returned = array_values(array_filter((array) ($data['skus'] ?? []), 'is_array'));

        foreach ($request->skus as $index => $sku) {
            $match = null;

            foreach ($returned as $row) {
                if (filled($sku['sku'] ?? null) && ($row['seller_sku'] ?? null) === $sku['sku']) {
                    $match = $row;
                }
            }

            $match ??= $returned[$index] ?? null;

            if (filled($match['id'] ?? null)) {
                $variants[$index] = (string) $match['id'];
            }
        }

        return new PublishResult($productId, $variants, $request->listed ? 'PENDING' : 'DRAFT');
    }

    public function updateProduct(ChannelAccount $account, string $productId, PublishRequest $request): void
    {
        $fields = array_flip($request->fields);
        $body = [];

        if (isset($fields['title'])) {
            $body['title'] = $request->title;
        }

        if (isset($fields['description'])) {
            $body['description'] = $request->description;
        }

        if (isset($fields['images']) && $request->images !== []) {
            $body['main_images'] = array_map(fn ($uri) => ['uri' => $uri], array_values($request->images));
        }

        if (isset($fields['weight'])) {
            $body['package_weight'] = ['value' => number_format($request->weightGrams / 1000, 3, '.', ''), 'unit' => 'KILOGRAM'];

            if ($request->dimensions) {
                $body['package_dimensions'] = [
                    'length' => (string) $request->dimensions[0],
                    'width' => (string) $request->dimensions[1],
                    'height' => (string) $request->dimensions[2],
                    'unit' => 'CENTIMETER',
                ];
            }
        }

        if ($body !== []) {
            $this->driver->post($account, '/product/products/'.rawurlencode($productId).'/partial_edit', $body);
        }
    }
}
