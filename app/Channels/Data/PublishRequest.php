<?php

namespace App\Channels\Data;

/**
 * Produk yang sudah disesuaikan untuk satu toko tujuan: kategori & atribut
 * tujuan, harga dan stok akhir per SKU, gambar sudah diunggah (ref milik
 * marketplace tujuan).
 *
 * attributes: [{id, values: [{id?: string, name: string}]}] dalam id
 * atribut kategori tujuan.
 * skus: [{sku, options: list<string>, price: float, stock: int, image: ?string (ref)}]
 * tiers: [{name, options: [{value, image: ?string (ref)}]}]
 */
final class PublishRequest
{
    /**
     * @param  list<string>  $images  ref gambar di marketplace tujuan
     * @param  array{0: int, 1: int, 2: int}|null  $dimensions
     * @param  list<array<string, mixed>>  $attributes
     * @param  list<array<string, mixed>>  $tiers
     * @param  list<array<string, mixed>>  $skus
     * @param  list<string>  $fields  hanya untuk pembaruan: title, description, images, weight
     */
    public function __construct(
        public readonly string $title,
        public readonly string $description,
        public readonly string $categoryId,
        public readonly array $images,
        public readonly int $weightGrams,
        public readonly ?array $dimensions,
        public readonly array $attributes,
        public readonly ?string $brandId,
        public readonly ?string $brandName,
        public readonly array $tiers,
        public readonly array $skus,
        public readonly string $currency,
        public readonly bool $listed = true,
        public readonly array $fields = [],
    ) {}
}
