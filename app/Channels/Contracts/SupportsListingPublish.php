<?php

namespace App\Channels\Contracts;

use App\Channels\Data\ProductDraft;
use App\Channels\Data\PublishRequest;
use App\Channels\Data\PublishResult;
use App\Models\ChannelAccount;

/**
 * Driver yang bisa membuat dan memperbarui produk di toko, dipakai modul
 * Salin & Terbitkan Produk (docs/SALIN-PRODUK.md).
 *
 * Galat mengikuti lapisan channel: ChannelPermanentError (mis. ditolak
 * marketplace karena isian) menggagalkan satu produk saja; batas laju,
 * token, dan jaringan menghentikan antrean untuk dicoba lagi.
 */
interface SupportsListingPublish
{
    /**
     * Pohon kategori toko.
     *
     * @return list<array{id: string, parent_id: ?string, name: string, leaf: bool}>
     */
    public function categories(ChannelAccount $account): array;

    /**
     * Atribut satu kategori daun.
     *
     * @return list<array{id: string, name: string, required: bool, type: string, values: list<array{id: string, name: string}>, units?: list<string>}>
     *                                                                                                                                                  type: select | multi | text | number
     */
    public function categoryAttributes(ChannelAccount $account, string $categoryId): array;

    /** Baca lengkap satu produk toko (judul, deskripsi, foto, variasi, berat, atribut). */
    public function productDetail(ChannelAccount $account, string $externalProductId): ProductDraft;

    /** Unggah satu gambar, kembalikan ref gambar milik marketplace. */
    public function uploadImage(ChannelAccount $account, string $contents, string $filename): string;

    public function createProduct(ChannelAccount $account, PublishRequest $request): PublishResult;

    /** Perbarui bidang $request->fields saja (judul, deskripsi, foto, berat). */
    public function updateProduct(ChannelAccount $account, string $externalProductId, PublishRequest $request): void;

    /** Batas isian marketplace: title_max, description_max, images_max, tiers_max. */
    public function listingLimits(): array;
}
