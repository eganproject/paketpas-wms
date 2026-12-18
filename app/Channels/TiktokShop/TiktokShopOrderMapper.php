<?php

namespace App\Channels\TiktokShop;

use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Models\ChannelOrder;
use Carbon\CarbonImmutable;

/**
 * Pesanan TikTok Shop (/order/202309/orders, /orders/search) → bentuk seragam.
 *
 * Status TikTok → Paketpas:
 *   UNPAID, ON_HOLD                      unpaid     (stok ditahan, belum dikirim;
 *                                                    ON_HOLD = pembeli masih bisa batal)
 *   AWAITING_SHIPMENT, PARTIALLY_SHIPPING,
 *   AWAITING_COLLECTION                  to_ship    (gudang menyiapkan)
 *   IN_TRANSIT                           shipped
 *   DELIVERED                            delivered
 *   COMPLETED                            completed
 *   CANCELLED                            cancelled
 *
 * Status yang belum dikenal dianggap unpaid (stok ditahan, tidak dikirim)
 * dan status aslinya tetap tersimpan.
 *
 * Satu line_item TikTok = satu unit barang, jadi baris dijumlahkan per
 * sku_id; baris yang dibatalkan sendiri (display_status CANCELLED) tidak
 * dihitung.
 *
 * TikTok selalu mengirim alamat & telepon penerima di jawaban pesanan; data
 * pribadi itu sengaja tidak dipetakan dan tidak disimpan.
 */
class TiktokShopOrderMapper
{
    public const STATUS_MAP = [
        'UNPAID' => ChannelOrder::STATUS_UNPAID,
        'ON_HOLD' => ChannelOrder::STATUS_UNPAID,
        'AWAITING_SHIPMENT' => ChannelOrder::STATUS_TO_SHIP,
        'PARTIALLY_SHIPPING' => ChannelOrder::STATUS_TO_SHIP,
        'AWAITING_COLLECTION' => ChannelOrder::STATUS_TO_SHIP,
        'IN_TRANSIT' => ChannelOrder::STATUS_SHIPPED,
        'DELIVERED' => ChannelOrder::STATUS_DELIVERED,
        'COMPLETED' => ChannelOrder::STATUS_COMPLETED,
        'CANCELLED' => ChannelOrder::STATUS_CANCELLED,
    ];

    /** Pesanan yang dikirim dari gudang TikTok sendiri, bukan gudang klien. */
    public const FULFILLED_BY_TIKTOK = 'FULFILLMENT_BY_TIKTOK';

    public static function status(string $tiktokStatus): string
    {
        return self::STATUS_MAP[strtoupper($tiktokStatus)] ?? ChannelOrder::STATUS_UNKNOWN;
    }

    /** @param  array<string, mixed>  $detail */
    public static function fulfilledByTiktok(array $detail): bool
    {
        return ($detail['fulfillment_type'] ?? null) === self::FULFILLED_BY_TIKTOK;
    }

    /** @param  array<string, mixed>  $detail */
    public static function toOrder(array $detail): ChannelOrderData
    {
        $status = (string) ($detail['status'] ?? '');
        $groups = [];

        foreach ($detail['line_items'] ?? [] as $line) {
            if (! is_array($line) || blank($line['sku_id'] ?? null) || ($line['display_status'] ?? null) === 'CANCELLED') {
                continue;
            }

            $groups[(string) $line['sku_id']][] = $line;
        }

        $items = [];

        foreach ($groups as $skuId => $lines) {
            $line = $lines[0];
            $qty = count($lines);
            $price = $line['sale_price'] ?? $line['original_price'] ?? null;
            $original = $line['original_price'] ?? null;
            $sku = trim((string) ($line['seller_sku'] ?? ''));

            $discounted = is_numeric($original) && is_numeric($price) && (float) $original > (float) $price;

            $items[] = new ChannelOrderItemData(
                quantity: $qty,
                externalProductId: filled($line['product_id'] ?? null) ? (string) $line['product_id'] : null,
                externalVariantId: (string) $skuId,
                externalSku: $sku === '' ? null : mb_substr($sku, 0, 100),
                name: self::name($line),
                // Harga asli + diskon baris: harga × jumlah − diskon = yang dibayar.
                unitPrice: self::money($discounted ? $original : $price),
                discountAmount: $discounted ? self::money(((float) $original - (float) $price) * $qty) : null,
                externalItemId: filled($line['id'] ?? null) ? (string) $line['id'] : null,
            );
        }

        $payment = is_array($detail['payment'] ?? null) ? $detail['payment'] : [];

        return new ChannelOrderData(
            externalOrderId: (string) ($detail['id'] ?? ''),
            status: self::status($status),
            items: $items,
            externalStatus: $status === '' ? null : mb_substr($status, 0, 40),
            currency: filled($payment['currency'] ?? null) ? mb_substr((string) $payment['currency'], 0, 3) : 'IDR',
            subtotalAmount: self::money($payment['sub_total'] ?? null),
            shippingFee: self::money($payment['shipping_fee'] ?? null),
            totalAmount: self::money($payment['total_amount'] ?? null),
            courier: filled($courier = $detail['shipping_provider'] ?? ($detail['line_items'][0]['shipping_provider_name'] ?? null))
                ? mb_substr((string) $courier, 0, 100) : null,
            trackingNumber: self::trackingNumber($detail),
            orderedAt: self::time($detail['create_time'] ?? null),
            paidAt: self::time($detail['paid_time'] ?? null),
            shipByAt: self::time($detail['rts_sla_time'] ?? $detail['shipping_due_time'] ?? null),
            updatedAt: self::time($detail['update_time'] ?? null),
            notice: self::multiPackageNotice($detail),
        );
    }

    /**
     * Semua resi pesanan ini. TikTok bisa memecah satu pesanan ke beberapa
     * paket, masing-masing dengan resinya sendiri.
     *
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    public static function trackingNumbers(array $detail): array
    {
        $all = [$detail['tracking_number'] ?? null];

        foreach ($detail['line_items'] ?? [] as $line) {
            $all[] = is_array($line) ? ($line['tracking_number'] ?? null) : null;
        }

        foreach ($detail['packages'] ?? [] as $package) {
            $all[] = is_array($package) ? ($package['tracking_number'] ?? null) : null;
        }

        return array_values(array_unique(array_map(
            fn ($t) => mb_substr((string) $t, 0, 100),
            array_filter($all, fn ($t) => is_scalar($t) && filled($t)),
        )));
    }

    /**
     * Paketpas memegang satu resi per pesanan. Pesanan yang dipecah ke
     * beberapa paket ditandai supaya gudang tahu ada label lain yang tidak
     * bisa discan di QC Kemas, bukan diam-diam kehilangan paketnya.
     *
     * @param  array<string, mixed>  $detail
     */
    public static function multiPackageNotice(array $detail): ?string
    {
        $packages = array_filter($detail['packages'] ?? [], 'is_array');
        $tracking = self::trackingNumbers($detail);
        $count = max(count($packages), count($tracking));

        if ($count < 2) {
            return null;
        }

        $list = $tracking === [] ? '' : ' (resi '.implode(', ', $tracking).')';

        return "Pesanan dikirim dalam {$count} paket{$list}. Paketpas memakai resi pertama untuk QC Kemas: kemas semua barangnya di resi itu atau cek paket lainnya di Seller Center.";
    }

    /** Paket pertama pesanan (dipakai atur kirim dan label). */
    public static function packageId(array $detail): ?string
    {
        $id = $detail['packages'][0]['id'] ?? $detail['line_items'][0]['package_id'] ?? null;

        return filled($id) ? (string) $id : null;
    }

    /** @param  array<string, mixed>  $detail */
    public static function trackingNumber(array $detail): ?string
    {
        $tracking = $detail['tracking_number'] ?? null;

        foreach ($detail['line_items'] ?? [] as $line) {
            $tracking ??= filled($line['tracking_number'] ?? null) ? $line['tracking_number'] : null;
        }

        return filled($tracking) ? mb_substr((string) $tracking, 0, 100) : null;
    }

    /** @param  array<string, mixed>  $line */
    private static function name(array $line): ?string
    {
        $name = trim((string) ($line['product_name'] ?? '').(filled($line['sku_name'] ?? null) ? ' - '.$line['sku_name'] : ''));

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
