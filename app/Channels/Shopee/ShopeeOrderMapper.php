<?php

namespace App\Channels\Shopee;

use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Models\ChannelOrder;
use Carbon\CarbonImmutable;

/**
 * Detail pesanan Shopee (/order/get_order_detail) → bentuk seragam.
 *
 * Status Shopee → Paketpas:
 *   UNPAID                                 unpaid     (stok ditahan, belum dikirim)
 *   READY_TO_SHIP, PROCESSED, RETRY_SHIP,  to_ship    (gudang menyiapkan)
 *   IN_CANCEL, INVOICE_PENDING
 *   SHIPPED                                shipped
 *   TO_CONFIRM_RECEIVE                     delivered
 *   COMPLETED                              completed
 *   CANCELLED                              cancelled
 *   TO_RETURN                              returned
 *
 * IN_CANCEL tetap to_ship: pembeli baru meminta batal, penjual masih bisa
 * menolak, jadi stoknya belum dilepas. Status yang belum dikenal dianggap
 * unpaid (stok ditahan, tidak dikirim) dan status aslinya tetap tersimpan.
 *
 * Data pribadi pembeli (nama penerima, alamat, telepon) sengaja tidak
 * diminta dari Shopee; yang disimpan hanya nama pengguna Shopee pembeli.
 */
class ShopeeOrderMapper
{
    public const STATUS_MAP = [
        'UNPAID' => ChannelOrder::STATUS_UNPAID,
        'READY_TO_SHIP' => ChannelOrder::STATUS_TO_SHIP,
        'PROCESSED' => ChannelOrder::STATUS_TO_SHIP,
        'RETRY_SHIP' => ChannelOrder::STATUS_TO_SHIP,
        'IN_CANCEL' => ChannelOrder::STATUS_TO_SHIP,
        'INVOICE_PENDING' => ChannelOrder::STATUS_TO_SHIP,
        'SHIPPED' => ChannelOrder::STATUS_SHIPPED,
        'TO_CONFIRM_RECEIVE' => ChannelOrder::STATUS_DELIVERED,
        'COMPLETED' => ChannelOrder::STATUS_COMPLETED,
        'CANCELLED' => ChannelOrder::STATUS_CANCELLED,
        'TO_RETURN' => ChannelOrder::STATUS_RETURNED,
    ];

    /** Status yang biasanya sudah punya nomor resi. */
    public const HAS_TRACKING = ['PROCESSED', 'RETRY_SHIP', 'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED'];

    /** Field tambahan get_order_detail. Tanpa recipient_address (data pribadi). */
    public const DETAIL_FIELDS = 'buyer_username,item_list,shipping_carrier,package_list,split_up,estimated_shipping_fee,actual_shipping_fee,total_amount,pay_time';

    public static function status(string $shopeeStatus): string
    {
        return self::STATUS_MAP[strtoupper($shopeeStatus)] ?? ChannelOrder::STATUS_UNKNOWN;
    }

    /** @param  array<string, mixed>  $detail */
    public static function toOrder(array $detail, ?string $trackingNumber = null): ChannelOrderData
    {
        $status = (string) ($detail['order_status'] ?? '');
        $items = [];
        $subtotal = 0.0;

        foreach ($detail['item_list'] ?? [] as $line) {
            if (! is_array($line) || ! isset($line['item_id'])) {
                continue;
            }

            $qty = max(0, (int) ($line['model_quantity_purchased'] ?? 0));
            $price = $line['model_discounted_price'] ?? $line['model_original_price'] ?? null;
            $original = $line['model_original_price'] ?? null;
            $modelId = (int) ($line['model_id'] ?? 0);
            $sku = trim((string) (($line['model_sku'] ?? '') !== '' ? $line['model_sku'] : ($line['item_sku'] ?? '')));

            if (is_numeric($price)) {
                $subtotal += (float) $price * $qty;
            }

            $discounted = is_numeric($original) && is_numeric($price) && (float) $original > (float) $price;

            $items[] = new ChannelOrderItemData(
                quantity: $qty,
                externalProductId: (string) $line['item_id'],
                externalVariantId: self::variantId($modelId),
                externalSku: $sku === '' ? null : mb_substr($sku, 0, 100),
                name: self::name($line),
                // Harga asli + diskon baris: harga × jumlah − diskon = yang dibayar.
                unitPrice: self::money($discounted ? $original : $price),
                discountAmount: $discounted ? self::money(((float) $original - (float) $price) * $qty) : null,
                externalItemId: isset($line['order_item_id']) ? (string) $line['order_item_id'] : null,
            );
        }

        $package = self::package($detail);

        return new ChannelOrderData(
            externalOrderId: (string) ($detail['order_sn'] ?? ''),
            status: self::status($status),
            items: $items,
            externalStatus: $status === '' ? null : mb_substr($status, 0, 40),
            buyerName: filled($detail['buyer_username'] ?? null) ? mb_substr((string) $detail['buyer_username'], 0, 150) : null,
            currency: (string) ($detail['currency'] ?? 'IDR'),
            subtotalAmount: $items === [] ? null : self::money($subtotal),
            shippingFee: self::money($detail['actual_shipping_fee'] ?? $detail['estimated_shipping_fee'] ?? null),
            totalAmount: self::money($detail['total_amount'] ?? null),
            courier: filled($courier = $detail['shipping_carrier'] ?? $package['shipping_carrier'] ?? null) ? mb_substr((string) $courier, 0, 100) : null,
            trackingNumber: filled($trackingNumber) ? mb_substr($trackingNumber, 0, 100) : null,
            orderedAt: self::time($detail['create_time'] ?? null),
            paidAt: self::time($detail['pay_time'] ?? null),
            shipByAt: self::time($detail['ship_by_date'] ?? null),
            updatedAt: self::time($detail['update_time'] ?? null),
        );
    }

    /** Barang tanpa variasi punya model_id 0; di Paketpas varian kosong. */
    public static function variantId(int|string|null $modelId): string
    {
        return (int) $modelId === 0 ? '' : (string) (int) $modelId;
    }

    /**
     * Nomor paket hanya untuk pesanan yang dipecah (split); pesanan biasa
     * ditolak Shopee bila package_number ikut dikirim.
     *
     * @param  array<string, mixed>  $detail
     */
    public static function packageNumber(array $detail): ?string
    {
        $packages = $detail['package_list'] ?? [];
        $split = ! empty($detail['split_up']) || (is_array($packages) && count($packages) > 1);

        return $split ? (($packages[0]['package_number'] ?? null) ?: null) : null;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private static function package(array $detail): array
    {
        $first = ($detail['package_list'] ?? [])[0] ?? [];

        return is_array($first) ? $first : [];
    }

    /** @param  array<string, mixed>  $line */
    private static function name(array $line): ?string
    {
        $name = trim((string) ($line['item_name'] ?? '').(filled($line['model_name'] ?? null) ? ' - '.$line['model_name'] : ''));

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    private static function money(mixed $value): ?string
    {
        return is_numeric($value) ? number_format((float) $value, 2, '.', '') : null;
    }

    private static function time(mixed $timestamp): ?CarbonImmutable
    {
        return is_numeric($timestamp) && (int) $timestamp > 0 ? CarbonImmutable::createFromTimestamp((int) $timestamp, date_default_timezone_get()) : null;
    }
}
