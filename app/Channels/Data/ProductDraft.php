<?php

namespace App\Channels\Data;

/**
 * Satu produk dalam bentuk netral, siap disalin ke toko mana pun. Dibuat dari
 * data barang Paketpas atau dibaca dari toko sumber (driver productDetail).
 *
 * Gambar berupa URL https marketplace atau "local:{path}" (disk public).
 *
 * tiers: jenis variasi berurutan, mis. [{name: "Warna", options: [{value:
 * "Merah", image: "..."}]}]. Tanpa variasi: tiers kosong dan skus berisi
 * tepat satu baris dengan options kosong.
 *
 * skus: [{sku, options: list<string> (nilai per tier, urut tiers), price,
 * stock, product_id (barang Paketpas bila diketahui), image}].
 *
 * attributes: atribut produk sumber, [{id?, name, values: list<string>,
 * value_ids?: list<string>, unit?}], dipakai untuk mengisi atribut kategori
 * tujuan berdasarkan nama bila id-nya tidak sama.
 */
final class ProductDraft
{
    /**
     * @param  list<string>  $images
     * @param  array{0: int, 1: int, 2: int}|null  $dimensions  panjang, lebar, tinggi (cm)
     * @param  list<array<string, mixed>>  $attributes
     * @param  list<array{name: string, options: list<array{value: string, image: ?string}>}>  $tiers
     * @param  list<array{sku: ?string, options: list<string>, price: ?float, stock: ?int, product_id: ?int, image: ?string}>  $skus
     */
    public function __construct(
        public string $title,
        public string $description,
        public ?string $categoryKey,
        public ?string $categoryLabel,
        public array $images,
        public ?int $weightGrams,
        public ?array $dimensions,
        public array $attributes,
        public ?string $brand,
        public array $tiers,
        public array $skus,
    ) {}

    public function hasVariations(): bool
    {
        return $this->tiers !== [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['title'] ?? ''),
            (string) ($data['description'] ?? ''),
            $data['categoryKey'] ?? null,
            $data['categoryLabel'] ?? null,
            array_values((array) ($data['images'] ?? [])),
            isset($data['weightGrams']) ? (int) $data['weightGrams'] : null,
            isset($data['dimensions']) && is_array($data['dimensions']) ? array_map('intval', array_values($data['dimensions'])) : null,
            array_values((array) ($data['attributes'] ?? [])),
            $data['brand'] ?? null,
            array_values((array) ($data['tiers'] ?? [])),
            array_values((array) ($data['skus'] ?? [])),
        );
    }
}
