<?php

namespace App\Channels\Shopee;

use App\Channels\Data\ProductDraft;
use App\Channels\Data\PublishRequest;
use App\Channels\Data\PublishResult;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Listings\DescriptionText;
use App\Channels\Shopee\Exceptions\ShopeeRequestRejected;
use App\Models\ChannelAccount;
use Illuminate\Support\Facades\Cache;

/**
 * Membuat, membaca, dan memperbarui produk Shopee untuk Salin & Terbitkan
 * Produk. Endpoint dan nama kolom dari dokumentasi Open Platform v2, belum
 * diuji ke API sungguhan: uji di sandbox dulu (docs/SALIN-PRODUK.md).
 *
 *  - kategori      product/get_category (language=id)
 *  - atribut       product/get_attribute_tree, cadangan product/get_attributes
 *  - gambar        media_space/upload_image → image_id
 *  - buat          product/add_item, lalu product/init_tier_variation bila bervariasi
 *  - perbarui      product/update_item
 *  - jasa kirim    logistics/get_channel_list (semua yang aktif di toko dinyalakan)
 */
class ShopeeListings
{
    public const LIMITS = [
        'title_max' => 120,
        'description_max' => 3000,
        'images_max' => 9,
        'tiers_max' => 2,
    ];

    public function __construct(private readonly ShopeeDriver $driver) {}

    /** @return list<array{id: string, parent_id: ?string, name: string, leaf: bool}> */
    public function categories(ChannelAccount $account): array
    {
        $rows = $this->driver->get($account, '/api/v2/product/get_category', ['language' => 'id'])['response']['category_list'] ?? [];
        $out = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['category_id'])) {
                continue;
            }

            $parent = (int) ($row['parent_category_id'] ?? 0);
            $out[] = [
                'id' => (string) $row['category_id'],
                'parent_id' => $parent > 0 ? (string) $parent : null,
                'name' => (string) ($row['display_category_name'] ?? $row['original_category_name'] ?? $row['category_id']),
                'leaf' => empty($row['has_children']),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function categoryAttributes(ChannelAccount $account, string $categoryId): array
    {
        try {
            $tree = $this->driver->get($account, '/api/v2/product/get_attribute_tree', [
                'category_id_list' => $categoryId,
                'language' => 'id',
            ])['response']['list'][0]['attribute_tree'] ?? null;
        } catch (ShopeeRequestRejected) {
            $tree = null;
        }

        if (is_array($tree)) {
            return array_values(array_filter(array_map(fn ($row) => is_array($row) ? $this->treeAttribute($row) : null, $tree)));
        }

        $rows = $this->driver->get($account, '/api/v2/product/get_attributes', [
            'category_id' => (int) $categoryId,
            'language' => 'id',
        ])['response']['attribute_list'] ?? [];

        return array_values(array_filter(array_map(fn ($row) => is_array($row) ? $this->legacyAttribute($row) : null, $rows)));
    }

    public function productDetail(ChannelAccount $account, string $itemId): ProductDraft
    {
        $item = $this->driver->get($account, '/api/v2/product/get_item_base_info', [
            'item_id_list' => $itemId,
        ])['response']['item_list'][0] ?? null;

        if (! is_array($item)) {
            throw new ChannelPermanentError("Produk Shopee {$itemId} tidak ditemukan di toko sumber.");
        }

        $description = (string) ($item['description'] ?? '');

        if ($description === '' && is_array($item['description_info']['extended_description']['field_list'] ?? null)) {
            $description = implode("\n", array_filter(array_map(
                fn ($field) => is_array($field) && ($field['field_type'] ?? '') === 'text' ? (string) ($field['text'] ?? '') : null,
                $item['description_info']['extended_description']['field_list'],
            )));
        }

        $dimension = $item['dimension'] ?? [];
        $dimensions = isset($dimension['package_length'], $dimension['package_width'], $dimension['package_height'])
            ? [(int) $dimension['package_length'], (int) $dimension['package_width'], (int) $dimension['package_height']]
            : null;

        $attributes = [];

        foreach ($item['attribute_list'] ?? [] as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }

            $values = array_values(array_filter((array) ($attribute['attribute_value_list'] ?? []), 'is_array'));
            $attributes[] = [
                'id' => (string) ($attribute['attribute_id'] ?? ''),
                'name' => (string) ($attribute['original_attribute_name'] ?? $attribute['attribute_name'] ?? ''),
                'values' => array_values(array_filter(array_map(fn ($v) => trim((string) ($v['original_value_name'] ?? $v['value_name'] ?? '')), $values))),
                'value_ids' => array_values(array_filter(array_map(fn ($v) => (string) ($v['value_id'] ?? ''), $values), fn ($id) => $id !== '' && $id !== '0')),
                'unit' => $values[0]['value_unit'] ?? null,
            ];
        }

        $images = array_values(array_filter((array) ($item['image']['image_url_list'] ?? []), fn ($url) => is_string($url) && str_starts_with($url, 'https://')));
        $basePrice = $item['price_info'][0]['original_price'] ?? null;
        $tiers = [];
        $skus = [];

        if (! empty($item['has_model'])) {
            $models = $this->driver->get($account, '/api/v2/product/get_model_list', ['item_id' => (int) $itemId])['response'] ?? [];

            foreach ($models['tier_variation'] ?? [] as $tier) {
                $tiers[] = [
                    'name' => (string) ($tier['name'] ?? 'Variasi'),
                    'options' => array_map(fn ($option) => [
                        'value' => (string) ($option['option'] ?? ''),
                        'image' => is_string($option['image']['image_url'] ?? null) ? $option['image']['image_url'] : null,
                    ], array_values(array_filter((array) ($tier['option_list'] ?? []), 'is_array'))),
                ];
            }

            foreach ($models['model'] ?? [] as $model) {
                if (! is_array($model)) {
                    continue;
                }

                $options = [];

                foreach ((array) ($model['tier_index'] ?? []) as $tier => $index) {
                    $options[] = (string) ($tiers[$tier]['options'][$index]['value'] ?? '');
                }

                $skus[] = [
                    'sku' => filled($model['model_sku'] ?? null) ? (string) $model['model_sku'] : null,
                    'options' => $options,
                    'price' => $this->number($model['price_info'][0]['original_price'] ?? null),
                    'stock' => $this->stock($model),
                    'product_id' => null,
                    'image' => null,
                ];
            }
        } else {
            $skus[] = [
                'sku' => filled($item['item_sku'] ?? null) ? (string) $item['item_sku'] : null,
                'options' => [],
                'price' => $this->number($basePrice),
                'stock' => $this->stock($item),
                'product_id' => null,
                'image' => null,
            ];
        }

        $weight = $this->number($item['weight'] ?? null);

        return new ProductDraft(
            title: (string) ($item['item_name'] ?? ''),
            description: $description,
            categoryKey: isset($item['category_id']) ? 'shopee:'.$item['category_id'] : null,
            categoryLabel: isset($item['category_id']) ? 'Shopee #'.$item['category_id'] : null,
            images: $images,
            weightGrams: $weight !== null ? (int) round($weight * 1000) : null,
            dimensions: $dimensions,
            attributes: $attributes,
            brand: filled($item['brand']['original_brand_name'] ?? null) ? (string) $item['brand']['original_brand_name'] : null,
            tiers: $tiers,
            skus: $skus,
        );
    }

    public function uploadImage(ChannelAccount $account, string $contents, string $filename): string
    {
        $response = $this->driver->client()->uploadImage((string) $account->external_shop_id, $contents, $filename)['response'] ?? [];
        $id = $response['image_info']['image_id'] ?? $response['image_info_list'][0]['image_info']['image_id'] ?? null;

        if (! filled($id)) {
            throw new ChannelPermanentError('Shopee tidak mengembalikan image_id untuk gambar '.$filename.'.');
        }

        return (string) $id;
    }

    public function createProduct(ChannelAccount $account, PublishRequest $request): PublishResult
    {
        if (count($request->tiers) > self::LIMITS['tiers_max']) {
            throw new ChannelPermanentError('Shopee hanya mendukung 2 jenis variasi.');
        }

        $prices = array_map(fn ($sku) => (float) $sku['price'], $request->skus);
        $stock = array_sum(array_map(fn ($sku) => max(0, (int) $sku['stock']), $request->skus));
        $single = $request->tiers === [];

        $body = array_filter([
            'item_name' => $request->title,
            'description' => $request->description,
            'original_price' => $single ? $prices[0] : min($prices),
            'seller_stock' => [['stock' => $single ? max(0, (int) $request->skus[0]['stock']) : $stock]],
            'weight' => round($request->weightGrams / 1000, 3),
            'dimension' => $request->dimensions ? [
                'package_length' => $request->dimensions[0],
                'package_width' => $request->dimensions[1],
                'package_height' => $request->dimensions[2],
            ] : null,
            'item_status' => $request->listed ? 'NORMAL' : 'UNLIST',
            'category_id' => (int) $request->categoryId,
            'image' => ['image_id_list' => array_values($request->images)],
            'item_sku' => $single ? ($request->skus[0]['sku'] ?? null) : null,
            'condition' => 'NEW',
            'brand' => [
                'brand_id' => (int) ($request->brandId ?? 0),
                'original_brand_name' => $request->brandName ?: 'NoBrand',
            ],
            'logistic_info' => array_map(fn ($id) => ['logistic_id' => $id, 'enabled' => true], $this->logistics($account)),
            'attribute_list' => array_map(fn ($attribute) => [
                'attribute_id' => (int) $attribute['id'],
                'attribute_value_list' => array_map(fn ($value) => array_filter([
                    'value_id' => (int) ($value['id'] ?? 0),
                    'original_value_name' => (int) ($value['id'] ?? 0) > 0 ? null : (string) $value['name'],
                    'value_unit' => $value['unit'] ?? null,
                ], fn ($v) => $v !== null), $attribute['values']),
            ], $request->attributes),
        ], fn ($value) => $value !== null);

        $itemId = (string) ($this->driver->post($account, '/api/v2/product/add_item', $body)['response']['item_id'] ?? '');

        if ($itemId === '') {
            throw new ChannelPermanentError('Shopee tidak mengembalikan item_id.');
        }

        if ($single) {
            return new PublishResult($itemId, [0 => '']);
        }

        $tierValues = array_map(fn ($tier) => array_map(fn ($option) => $option['value'], $tier['options']), $request->tiers);

        try {
            $response = $this->driver->post($account, '/api/v2/product/init_tier_variation', [
                'item_id' => (int) $itemId,
                'tier_variation' => array_map(fn ($tier) => [
                    'name' => mb_substr((string) $tier['name'], 0, 14),
                    'option_list' => array_map(fn ($option) => array_filter([
                        'option' => mb_substr((string) $option['value'], 0, 20),
                        'image' => filled($option['image'] ?? null) ? ['image_id' => $option['image']] : null,
                    ]), $tier['options']),
                ], $request->tiers),
                'model' => array_map(fn ($sku) => array_filter([
                    'tier_index' => array_map(fn ($value, $tier) => (int) array_search($value, $tierValues[$tier], true), $sku['options'], array_keys($sku['options'])),
                    'original_price' => (float) $sku['price'],
                    'model_sku' => $sku['sku'] ?? null,
                    'seller_stock' => [['stock' => max(0, (int) $sku['stock'])]],
                ], fn ($v) => $v !== null), $request->skus),
            ])['response'] ?? [];
        } catch (ChannelPermanentError $e) {
            // Produk induk sudah terbuat; laporkan agar tidak dibuat ganda.
            throw new ChannelPermanentError("Produk Shopee {$itemId} terbuat tanpa variasi: ".$e->getMessage());
        }

        $variants = [];

        foreach ($response['model'] ?? [] as $model) {
            if (! is_array($model) || ! isset($model['model_id'])) {
                continue;
            }

            foreach ($request->skus as $index => $sku) {
                $tierIndex = array_map(fn ($value, $tier) => (int) array_search($value, $tierValues[$tier], true), $sku['options'], array_keys($sku['options']));

                if ($tierIndex === array_map('intval', (array) ($model['tier_index'] ?? []))) {
                    $variants[$index] = ShopeeOrderMapper::variantId($model['model_id']);
                }
            }
        }

        ksort($variants);

        return new PublishResult($itemId, $variants);
    }

    public function updateProduct(ChannelAccount $account, string $itemId, PublishRequest $request): void
    {
        $fields = array_flip($request->fields);
        $body = ['item_id' => (int) $itemId];

        if (isset($fields['title'])) {
            $body['item_name'] = $request->title;
        }

        if (isset($fields['description'])) {
            $body['description'] = $request->description;
        }

        if (isset($fields['images']) && $request->images !== []) {
            $body['image'] = ['image_id_list' => array_values($request->images)];
        }

        if (isset($fields['weight'])) {
            $body['weight'] = round($request->weightGrams / 1000, 3);

            if ($request->dimensions) {
                $body['dimension'] = [
                    'package_length' => $request->dimensions[0],
                    'package_width' => $request->dimensions[1],
                    'package_height' => $request->dimensions[2],
                ];
            }
        }

        if (count($body) > 1) {
            $this->driver->post($account, '/api/v2/product/update_item', $body);
        }
    }

    /** Teks deskripsi Shopee: polos, tanpa HTML. */
    public static function description(string $text): string
    {
        return DescriptionText::plain($text);
    }

    /** @return list<int> jasa kirim aktif di toko (disimpan 12 jam) */
    private function logistics(ChannelAccount $account): array
    {
        return Cache::remember('shopee:logistics:'.$account->id, now()->addHours(12), function () use ($account) {
            $rows = $this->driver->get($account, '/api/v2/logistics/get_channel_list')['response']['logistics_channel_list'] ?? [];

            return array_values(array_map(
                fn ($row) => (int) $row['logistics_channel_id'],
                array_filter($rows, fn ($row) => is_array($row) && ! empty($row['enabled']) && isset($row['logistics_channel_id'])),
            ));
        });
    }

    /** @param  array<string, mixed>  $row */
    private function treeAttribute(array $row): ?array
    {
        if (! isset($row['attribute_id'])) {
            return null;
        }

        $inputType = (int) ($row['attribute_info']['input_type'] ?? 3);
        $name = (string) ($row['name'] ?? $row['display_attribute_name'] ?? $row['attribute_id']);

        foreach ((array) ($row['multi_lang'] ?? []) as $lang) {
            if (is_array($lang) && ($lang['language'] ?? '') === 'id' && filled($lang['value'] ?? null)) {
                $name = (string) $lang['value'];
            }
        }

        return [
            'id' => (string) $row['attribute_id'],
            'name' => $name,
            'required' => ! empty($row['mandatory']),
            'type' => match ($inputType) {
                1, 2 => 'select',
                4, 5 => 'multi',
                default => in_array((int) ($row['attribute_info']['input_validation_type'] ?? 0), [1, 2], true) ? 'number' : 'text',
            },
            'custom' => in_array($inputType, [2, 3, 5], true),
            'values' => $this->values($row['attribute_value_list'] ?? []),
            'units' => array_values(array_map('strval', (array) ($row['attribute_info']['attribute_unit_list'] ?? []))),
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function legacyAttribute(array $row): ?array
    {
        if (! isset($row['attribute_id'])) {
            return null;
        }

        $type = strtoupper((string) ($row['input_type'] ?? 'TEXT_FILED'));

        return [
            'id' => (string) $row['attribute_id'],
            'name' => (string) ($row['display_attribute_name'] ?? $row['original_attribute_name'] ?? $row['attribute_id']),
            'required' => ! empty($row['is_mandatory']),
            'type' => match (true) {
                str_starts_with($type, 'MULTIPLE') => 'multi',
                $type === 'DROP_DOWN' || $type === 'COMBO_BOX' => 'select',
                str_contains(strtoupper((string) ($row['input_validation_type'] ?? '')), 'INT') => 'number',
                default => 'text',
            },
            'custom' => $type !== 'DROP_DOWN' && $type !== 'MULTIPLE_SELECT',
            'values' => $this->values($row['attribute_value_list'] ?? []),
            'units' => [],
        ];
    }

    /** @return list<array{id: string, name: string}> */
    private function values(mixed $rows): array
    {
        $out = [];

        foreach ((array) $rows as $value) {
            if (is_array($value) && isset($value['value_id'])) {
                $out[] = [
                    'id' => (string) $value['value_id'],
                    'name' => (string) ($value['display_value_name'] ?? $value['name'] ?? $value['original_value_name'] ?? $value['value_id']),
                ];
            }
        }

        return $out;
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** @param  array<string, mixed>  $priced */
    private function stock(array $priced): ?int
    {
        $stock = $priced['stock_info_v2']['summary_info']['total_available_stock']
            ?? (isset($priced['stock_info_v2']['seller_stock']) ? array_sum(array_column($priced['stock_info_v2']['seller_stock'], 'stock')) : null);

        return is_numeric($stock) ? (int) $stock : null;
    }
}
