<?php

namespace App\Channels\Listings;

use App\Channels\Data\PublishRequest;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\SecretRedactor;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ListingCopyBatch;
use App\Models\ListingCopyItem;
use App\Models\ListingPublication;
use App\Models\Product;
use App\Models\ProductGroup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Mengerjakan satu ListingCopyItem: membaca sumber, menyesuaikan untuk toko
 * tujuan, mengunggah foto, membuat/memperbarui produk, lalu mencatat
 * listing baru (langsung terpasang ke barang Paketpas, jadi stok & harga
 * ikut tersinkron) dan publikasinya.
 *
 * Galat isian/penolakan marketplace (ChannelPermanentError) menggagalkan
 * item ini saja. Galat lain (batas laju, token, jaringan) dilempar supaya
 * antrean mengulang nanti; item kembali "menunggu".
 */
class ListingPublisher
{
    public function __construct(
        private readonly DraftFactory $drafts,
        private readonly DraftComposer $composer,
        private readonly CategoryCatalog $catalog,
        private readonly ImageFetcher $images,
    ) {}

    public function process(ListingCopyItem $item, ListingCopyBatch $batch): void
    {
        $target = $batch->targetAccount ?? throw new ChannelPermanentError('Toko tujuan sudah dihapus.');
        $source = $batch->sourceAccount;

        $item->forceFill(['status' => ListingCopyItem::STATUS_PROCESSING, 'attempts' => $item->attempts + 1])->save();

        try {
            $batch->mode === ListingCopyBatch::MODE_UPDATE
                ? $this->update($item, $batch, $target)
                : $this->create($item, $batch, $target, $source);
        } catch (ChannelPermanentError $e) {
            $item->forceFill([
                'status' => ListingCopyItem::STATUS_FAILED,
                'message' => SecretRedactor::message($e->getMessage(), $target, 1000),
                'processed_at' => now(),
            ])->save();
        } catch (\Throwable $e) {
            $item->forceFill([
                'status' => ListingCopyItem::STATUS_PENDING,
                'message' => 'Dicoba lagi: '.SecretRedactor::message($e->getMessage(), $target, 500),
            ])->save();

            throw $e;
        }
    }

    private function create(ListingCopyItem $item, ListingCopyBatch $batch, ChannelAccount $target, ?ChannelAccount $source): void
    {
        $fromPaketpas = $batch->source_type === ListingCopyBatch::SOURCE_PAKETPAS;

        // Sudah pernah dibuat (mis. diulang setelah galat jaringan): jangan dobel.
        if ($fromPaketpas && $existing = ListingPublication::query()
            ->where('channel_account_id', $target->id)
            ->where('source_ref', $item->source_ref)
            ->first()) {
            $item->forceFill([
                'status' => ListingCopyItem::STATUS_SKIPPED,
                'message' => "Sudah ada di toko ini (produk {$existing->external_product_id}). Pakai Perbarui dari Master untuk mengubah isinya.",
                'target_external_product_id' => $existing->external_product_id,
                'processed_at' => now(),
            ])->save();

            return;
        }

        $draft = $this->drafts->make($item->source_ref, $source);
        $composed = $this->composer->compose($draft, $target, $batch->options ?? [], $item->overrides ?? [], $fromPaketpas);

        if (! $composed['ok']) {
            throw new ChannelPermanentError(collect($composed['issues'])->where('level', DraftComposer::ERROR)->pluck('message')->implode(' '));
        }

        $driver = $this->catalog->driver($target);
        $request = $this->request($composed, $target, uploadImages: true);
        $result = $driver->createProduct($target, $request);

        DB::transaction(function () use ($item, $batch, $target, $composed, $result, $draft, $fromPaketpas) {
            foreach ($composed['skus'] as $index => $sku) {
                if (! array_key_exists($index, $result->variants)) {
                    continue;
                }

                $listing = ChannelListing::query()->firstOrNew([
                    'channel_account_id' => $target->id,
                    'external_product_id' => $result->externalProductId,
                    'external_variant_id' => $result->variants[$index],
                ]);
                $listing->fill([
                    'external_sku' => $sku['sku'],
                    'title' => mb_substr($composed['title'], 0, 255),
                    'variant_name' => $sku['options'] === [] ? null : mb_substr(implode(', ', $sku['options']), 0, 255),
                    'channel_price' => $sku['price'],
                    'channel_stock' => $sku['stock'],
                    'channel_status' => $result->status,
                    'last_seen_at' => now(),
                    'removed_at' => null,
                ]);
                $listing->forceFill([
                    'product_id' => $sku['product_id'],
                    'match_type' => $sku['product_id'] ? ChannelListing::MATCH_MANUAL : null,
                    'stock_pushed' => $sku['stock'],
                    'price_pushed' => $sku['price'],
                ])->save();
            }

            if ($fromPaketpas) {
                ListingPublication::query()->updateOrCreate(
                    ['channel_account_id' => $target->id, 'external_product_id' => $result->externalProductId],
                    [
                        'source_ref' => $item->source_ref,
                        'title' => mb_substr($composed['title'], 0, 255),
                        'content_hash' => DraftFactory::contentHash($draft),
                        'synced_at' => now(),
                    ],
                );

                if ($batch->option('save_master', true)) {
                    $this->saveMaster($item->source_ref, $item->overrides ?? []);
                }
            }

            $item->forceFill([
                'status' => ListingCopyItem::STATUS_SUCCESS,
                'message' => $composed['listed'] ? 'Produk dibuat dan dikirim untuk tayang.' : 'Produk dibuat sebagai arsip/draf.',
                'target_external_product_id' => $result->externalProductId,
                'result' => [
                    'variants' => count($result->variants),
                    'warnings' => collect($composed['issues'])->where('level', DraftComposer::WARNING)->pluck('message')->values()->all(),
                    'status' => $result->status,
                ],
                'processed_at' => now(),
            ])->save();
        });
    }

    private function update(ListingCopyItem $item, ListingCopyBatch $batch, ChannelAccount $target): void
    {
        $publication = ListingPublication::query()
            ->where('channel_account_id', $target->id)
            ->whereKey((int) str_replace('publication:', '', $item->source_ref))
            ->first() ?? throw new ChannelPermanentError('Produk terbitan ini sudah tidak ada.');

        $draft = $this->drafts->make($publication->source_ref);
        $fields = array_values(array_intersect((array) $batch->option('fields', []), ['title', 'description', 'images', 'weight']));

        if ($fields === []) {
            throw new ChannelPermanentError('Tidak ada bagian yang dipilih untuk diperbarui.');
        }

        $composed = $this->composer->compose($draft, $target, ['stock_mode' => 'zero'] + ($batch->options ?? []), [], true);
        $blocking = collect($composed['issues'])->where('level', DraftComposer::ERROR)->pluck('message')
            ->filter(fn ($m) => ! str_contains($m, 'Harga') && ! str_contains($m, 'Kategori') && ! str_contains($m, 'Atribut'))
            ->filter(fn ($m) => in_array('weight', $fields, true) || ! str_contains($m, 'Berat'))
            ->filter(fn ($m) => in_array('images', $fields, true) || ! str_contains($m, 'foto'));

        if ($blocking->isNotEmpty()) {
            throw new ChannelPermanentError($blocking->implode(' '));
        }

        $request = $this->request($composed + ['category_id' => $composed['category_id'] ?? ''], $target, uploadImages: in_array('images', $fields, true), fields: $fields);
        $this->catalog->driver($target)->updateProduct($target, $publication->external_product_id, $request);

        if (in_array('title', $fields, true)) {
            ChannelListing::query()
                ->where('channel_account_id', $target->id)
                ->where('external_product_id', $publication->external_product_id)
                ->update(['title' => mb_substr($composed['title'], 0, 255)]);
        }

        $publication->forceFill([
            'title' => in_array('title', $fields, true) ? mb_substr($composed['title'], 0, 255) : $publication->title,
            'content_hash' => DraftFactory::contentHash($draft),
            'synced_at' => now(),
        ])->save();

        $item->forceFill([
            'status' => ListingCopyItem::STATUS_SUCCESS,
            'message' => 'Diperbarui: '.collect($fields)->map(fn ($f) => ['title' => 'judul', 'description' => 'deskripsi', 'images' => 'foto', 'weight' => 'berat & ukuran'][$f])->implode(', ').'.',
            'target_external_product_id' => $publication->external_product_id,
            'processed_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $composed
     * @param  list<string>  $fields
     */
    private function request(array $composed, ChannelAccount $target, bool $uploadImages, array $fields = []): PublishRequest
    {
        $upload = fn (?string $ref) => $ref && $uploadImages ? $this->upload($target, $ref) : null;
        $tiers = array_map(fn ($tier) => [
            'name' => $tier['name'],
            'options' => array_map(fn ($option) => ['value' => $option['value'], 'image' => $upload($option['image'] ?? null)], $tier['options']),
        ], $composed['tiers']);

        return new PublishRequest(
            title: $composed['title'],
            description: $composed['description'],
            categoryId: (string) ($composed['category_id'] ?? ''),
            images: $uploadImages ? array_values(array_filter(array_map($upload, $composed['images']))) : [],
            weightGrams: max(1, (int) $composed['weight_grams']),
            dimensions: $composed['dimensions'],
            attributes: $composed['attributes'],
            brandId: null,
            brandName: null,
            tiers: $tiers,
            skus: array_map(fn ($sku) => [
                'sku' => $sku['sku'],
                'options' => $sku['options'],
                'price' => (float) $sku['price'],
                'stock' => (int) $sku['stock'],
            ], $composed['skus']),
            currency: $composed['currency'],
            listed: (bool) $composed['listed'],
            fields: $fields,
        );
    }

    /** Unggah sekali per toko per gambar sumber (diingat 7 hari). */
    private function upload(ChannelAccount $target, string $ref): string
    {
        $key = 'listing-studio:image:'.$target->id.':'.sha1($ref);

        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }

        [$contents, $filename] = $this->images->fetch($ref);
        $uploaded = $this->catalog->driver($target)->uploadImage($target, $contents, $filename);
        Cache::put($key, $uploaded, now()->addDays(7));

        return $uploaded;
    }

    /**
     * Simpan isian pratinjau (deskripsi, berat, ukuran) ke data barang supaya
     * kiriman berikutnya tidak perlu diisi lagi.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function saveMaster(string $ref, array $overrides): void
    {
        $values = array_filter([
            'weight_grams' => isset($overrides['weight_grams']) && (int) $overrides['weight_grams'] > 0 ? (int) $overrides['weight_grams'] : null,
            'length_cm' => isset($overrides['length_cm']) && (int) $overrides['length_cm'] > 0 ? (int) $overrides['length_cm'] : null,
            'width_cm' => isset($overrides['width_cm']) && (int) $overrides['width_cm'] > 0 ? (int) $overrides['width_cm'] : null,
            'height_cm' => isset($overrides['height_cm']) && (int) $overrides['height_cm'] > 0 ? (int) $overrides['height_cm'] : null,
        ]);
        $description = isset($overrides['description']) ? trim((string) $overrides['description']) : '';
        [$type, $id] = array_pad(explode(':', $ref, 2), 2, '');

        if ($type === 'group') {
            if ($values !== []) {
                Product::query()->where('product_group_id', (int) $id)->update($values);
            }

            if ($description !== '') {
                ProductGroup::query()->whereKey((int) $id)->update(['description' => $description]);
            }
        } elseif ($type === 'product') {
            $values += $description !== '' ? ['description' => $description] : [];

            if ($values !== []) {
                Product::query()->whereKey((int) $id)->update($values);
            }
        }
    }
}
