<?php

namespace App\Channels;

use App\Channels\Data\ChannelReturnData;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelReturn;
use App\Models\Product;
use App\Models\ReturnReceipt;
use App\Services\BundleExploder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menyimpan retur marketplace dan menyiapkan dokumen retur gudangnya.
 *
 * Begitu pembeli mengirim balik barangnya (retur punya resi), dokumen
 * "Penerimaan Retur" berstatus draf dibuat dengan isi dari listing yang
 * sudah dipetakan ke SKU internal. Alur gudang tidak berubah: paket tetap
 * harus discan resinya saat tiba, kondisi barang diperiksa, lalu dokumen
 * diajukan dan disetujui seperti biasa. Stok baru berubah saat disetujui.
 *
 * - Retur tanpa barang kembali (refund saja/dibatalkan) tidak dibuatkan dokumen.
 * - Bila gudang sudah punya dokumen untuk resi/pesanan itu, dokumen itu
 *   yang ditautkan; tidak dibuat dobel.
 * - Barang yang belum dipetakan membuat retur menunggu pemetaan SKU.
 * - Dokumen yang dihapus gudang tidak dibuat ulang.
 */
class ChannelReturnLinker
{
    public function __construct(private readonly BundleExploder $exploder) {}

    public function record(ChannelAccount $account, ChannelReturnData $data): ChannelReturn
    {
        $return = ChannelReturn::query()->firstOrNew([
            'channel_account_id' => $account->id,
            'external_return_id' => $data->returnSn,
        ]);

        $return->fill([
            'external_order_id' => $data->orderSn !== '' ? $data->orderSn : null,
            'status' => $data->status,
            'reason' => $data->reason,
            'needs_goods_back' => $data->expectsGoodsBack(),
            'is_final' => $data->isFinal(),
            // Resi yang sudah pernah terbaca tidak dihapus oleh balasan yang kosong.
            'tracking_number' => $data->trackingNumber ?? $return->tracking_number,
            'refund_amount' => $data->refundAmount,
            'items' => $data->items,
            'external_created_at' => $data->createdAt,
            'external_updated_at' => $data->updatedAt,
        ])->save();

        return $this->link($return);
    }

    /** Coba lagi retur yang menunggu resi/pemetaan (tanpa memanggil marketplace). */
    public function retryPending(?ChannelAccount $account = null): int
    {
        $linked = 0;

        ChannelReturn::query()
            ->pending()
            ->when($account, fn ($q) => $q->where('channel_account_id', $account->id))
            ->orderBy('id')
            ->each(function (ChannelReturn $return) use (&$linked) {
                if ($this->link($return)->link_status === ChannelReturn::LINK_LINKED) {
                    $linked++;
                }
            });

        return $linked;
    }

    public function link(ChannelReturn $return): ChannelReturn
    {
        return DB::transaction(function () use ($return) {
            /** @var ChannelReturn $return */
            $return = ChannelReturn::query()->with('account')->lockForUpdate()->findOrFail($return->id);

            if ($return->return_receipt_id !== null) {
                return $this->mark($return, ChannelReturn::LINK_LINKED);
            }

            // Pernah punya dokumen, lalu dokumennya dihapus gudang.
            if ($return->linked_at !== null) {
                return $this->mark($return, ChannelReturn::LINK_DISMISSED);
            }

            if (! $return->needs_goods_back) {
                return $this->mark($return, ChannelReturn::LINK_NOT_NEEDED);
            }

            if ($existing = $this->existingReceipt($return)) {
                return $this->attach($return, $existing);
            }

            if (blank($return->tracking_number)) {
                return $this->mark($return, ChannelReturn::LINK_WAITING);
            }

            [$lines, $unmapped] = $this->lines($return);

            if ($unmapped !== []) {
                return $this->mark($return, ChannelReturn::LINK_NEEDS_MAPPING,
                    Str::limit('Belum dipetakan: '.implode(', ', $unmapped), 250));
            }

            if ($lines === []) {
                return $this->mark($return, ChannelReturn::LINK_NOT_NEEDED, 'Retur tanpa barang.');
            }

            return $this->attach($return, $this->createReceipt($return, $lines));
        });
    }

    /** Dokumen gudang yang sudah ada untuk resi atau pesanan retur ini. */
    private function existingReceipt(ChannelReturn $return): ?ReturnReceipt
    {
        if (blank($return->tracking_number) && blank($return->external_order_id)) {
            return null;
        }

        $taken = ChannelReturn::query()
            ->whereNotNull('return_receipt_id')
            ->whereKeyNot($return->id)
            ->pluck('return_receipt_id');

        return ReturnReceipt::query()
            ->where('type', ReturnReceipt::TYPE_MARKETPLACE)
            ->whereNotIn('id', $taken)
            ->where(function ($q) use ($return) {
                if (filled($return->tracking_number)) {
                    $q->orWhere('tracking_number', $return->tracking_number);
                }
                if (filled($return->external_order_id)) {
                    $q->orWhere('reference', $return->external_order_id);
                }
            })
            ->latest('id')
            ->first();
    }

    /**
     * Baris dokumen dari barang retur. Paket (bundle) dipecah ke barang isinya
     * seperti retur dari resi import.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function lines(ChannelReturn $return): array
    {
        $raw = [];
        $unmapped = [];

        foreach ($return->items ?? [] as $item) {
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($quantity <= 0) {
                continue;
            }

            $externalProductId = (string) ($item['external_product_id'] ?? '');
            $externalVariantId = (string) ($item['external_variant_id'] ?? '');

            // Retur TikTok hanya membawa nomor SKU (varian), tanpa nomor produk.
            $productId = $externalProductId === '' && $externalVariantId === ''
                ? null
                : ChannelListing::query()
                    ->where('channel_account_id', $return->channel_account_id)
                    ->when($externalProductId !== '', fn ($q) => $q->where('external_product_id', $externalProductId))
                    ->where('external_variant_id', $externalVariantId)
                    ->value('product_id');

            $sku = filled($item['external_sku'] ?? null) ? (string) $item['external_sku'] : null;

            if ($productId === null && $sku !== null) {
                $productId = Product::query()->where('sku', $sku)->value('id');
            }

            if ($productId === null) {
                $unmapped[] = $sku ?? ($externalProductId !== '' ? $externalProductId : ($externalVariantId !== '' ? $externalVariantId : '?'));

                continue;
            }

            $raw[] = ['product_id' => $productId, 'quantity' => $quantity, 'note' => $sku];
        }

        if ($unmapped !== []) {
            return [[], array_values(array_unique($unmapped))];
        }

        $items = array_map(fn (array $line) => [
            'product_id' => $line['product_id'],
            'quantity' => $line['quantity'],
            // Kondisi sebenarnya diisi operator saat paket tiba.
            'good_quantity' => $line['quantity'],
            'damaged_quantity' => 0,
            'note' => $line['note'] ?? null,
        ], $this->exploder->explode($raw)->items);

        return [$items, []];
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function createReceipt(ChannelReturn $return, array $lines): ReturnReceipt
    {
        $account = $return->account;
        $label = self::marketplaceLabel($account->channel);

        // Retur diterima di gudang yang dulu mengirim pesanannya (bisa
        // diubah di dokumen retur). Tanpa pesanan gudang: gudang default.
        $warehouseId = \App\Models\ChannelOrder::query()
            ->where('channel_account_id', $account->id)
            ->where('external_order_id', $return->external_order_id)
            ->whereNotNull('shipment_order_id')
            ->with('shipmentOrder:id,warehouse_id')
            ->first()?->shipmentOrder?->warehouse_id;

        $receipt = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(),
            'warehouse_id' => $warehouseId,
            'date' => now()->toDateString(),
            'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => "Pembeli {$label}",
            'marketplace' => $label,
            'tracking_number' => $return->tracking_number,
            'reference' => $return->external_order_id,
            'reason' => self::receiptReason($return->reason),
            'note' => "Disiapkan otomatis dari retur {$label} {$return->external_return_id} (toko {$account->name}). "
                .'Scan resi dan periksa kondisi barang saat paket tiba.',
            'status' => ReturnReceipt::STATUS_DRAFT,
            // Isian "semua layak jual" di bawah hanya tebakan mesin.
            'condition_pending' => true,
        ]);

        $receipt->items()->createMany($lines);

        return $receipt;
    }

    private function attach(ChannelReturn $return, ReturnReceipt $receipt): ChannelReturn
    {
        $return->forceFill([
            'return_receipt_id' => $receipt->id,
            'linked_at' => now(),
        ]);

        return $this->mark($return, ChannelReturn::LINK_LINKED);
    }

    private function mark(ChannelReturn $return, string $status, ?string $note = null): ChannelReturn
    {
        $return->forceFill(['link_status' => $status, 'link_note' => $note])->save();

        return $return;
    }

    public static function marketplaceLabel(string $channel): string
    {
        return match ($channel) {
            'shopee' => 'Shopee',
            'tiktok_shop' => 'TikTok Shop',
            default => Str::headline($channel),
        };
    }

    /** Alasan retur marketplace ke pilihan alasan dokumen retur gudang. */
    public static function receiptReason(?string $reason): string
    {
        return match ($reason) {
            'damaged' => 'Barang rusak',
            'wrong_item' => 'Salah kirim',
            'not_as_described', 'wrong_size', 'missing' => 'Tidak sesuai pesanan',
            'changed_mind' => 'Pembeli berubah pikiran',
            default => 'Lainnya',
        };
    }
}
