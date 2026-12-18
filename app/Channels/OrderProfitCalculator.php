<?php

namespace App\Channels;

use App\Models\AppSetting;
use App\Models\ChannelOrder;
use App\Models\ChannelOrderItem;

/**
 * Laba satu pesanan marketplace:
 *
 *   laba = harga jual − potongan marketplace − ongkir ditanggung penjual
 *          − voucher penjual − biaya lain − HPP
 *
 *  - harga jual  Σ (harga satuan × jumlah − diskon) per baris, atau subtotal
 *                pesanan bila baris tidak membawa harga.
 *  - HPP         Σ HPP satuan yang dicatat saat pesanan masuk × jumlah
 *                (paket = jumlah HPP isinya). Satu baris tanpa HPP membuat
 *                HPP dan laba pesanan itu kosong, bukan nol.
 *  - potongan    isian manual, atau data keuangan marketplace, atau
 *                perkiraan dari persen potongan di Ringkasan Bisnis.
 *  - ongkir      isian manual, atau data keuangan marketplace, atau 0.
 *  - voucher     isian manual, atau voucher toko dari rincian dana Shopee
 *                (voucher_from_seller), atau 0. Diskon per barang sudah
 *                masuk harga jual.
 *  - dana        dana yang benar-benar cair (Rekonsiliasi Dana,
 *                payout_amount), atau dana seharusnya dari rincian dana
 *                pesanan (settlement_amount).
 *  - biaya lain  isian manual; bila tidak ada dan dana diketahui, selisih
 *                yang tersisa (penyesuaian, biaya yang belum terpetakan)
 *                supaya laba = dana − HPP.
 */
class OrderProfitCalculator
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_MARKETPLACE = 'marketplace';

    public const SOURCE_ESTIMATE = 'estimate';

    public const SOURCE_PAYOUT = 'payout';

    /** Kunci voucher toko di rincian dana marketplace (angka negatif = ditanggung penjual). */
    private const VOUCHER_KEYS = ['voucher_from_seller'];

    /** Status yang dihitung sebagai penjualan. */
    public const COUNTED_STATUSES = [
        ChannelOrder::STATUS_TO_SHIP, ChannelOrder::STATUS_SHIPPED,
        ChannelOrder::STATUS_DELIVERED, ChannelOrder::STATUS_COMPLETED,
    ];

    /** @var array<string, float>|null */
    private ?array $feePercents = null;

    /**
     * @return array{revenue: ?float, fee: float, shipping: float, voucher: float, other: float, cost: ?float,
     *               profit: ?float, margin: ?float, source: string, fee_estimated: bool, missing_cost: bool,
     *               settlement: ?float, payout: ?float, received: ?float}
     */
    public function forOrder(ChannelOrder $order): array
    {
        $items = $order->items;
        $revenue = $this->revenue($order);

        $missingCost = $items->isEmpty() || $items->contains(fn (ChannelOrderItem $i) => $i->unit_cost === null);
        $cost = $missingCost ? null : round((float) $items->sum(fn (ChannelOrderItem $i) => (float) $i->unit_cost * $i->quantity), 2);

        $manual = $order->manual_fee_amount !== null || $order->manual_shipping_cost !== null
            || $order->manual_other_cost !== null || $order->manual_voucher_amount !== null;
        $settlement = $order->settlement_amount !== null ? (float) $order->settlement_amount : null;
        $payout = $order->payout_amount !== null ? (float) $order->payout_amount : null;
        $received = $payout ?? $settlement;

        $feeEstimated = false;
        if ($order->manual_fee_amount !== null) {
            $fee = (float) $order->manual_fee_amount;
        } elseif ($order->fee_amount !== null) {
            $fee = (float) $order->fee_amount;
        } else {
            $fee = round(($revenue ?? 0) * $this->feePercent($order) / 100, 2);
            $feeEstimated = true;
        }

        $shipping = (float) ($order->manual_shipping_cost ?? $order->shipping_cost_amount ?? 0);
        $voucher = $order->manual_voucher_amount !== null ? (float) $order->manual_voucher_amount : $this->marketplaceVoucher($order);

        $noManualCosts = $order->manual_fee_amount === null && $order->manual_shipping_cost === null && $order->manual_voucher_amount === null;
        if ($order->manual_other_cost !== null) {
            $other = (float) $order->manual_other_cost;
        } elseif ($received !== null && $revenue !== null && $noManualCosts) {
            $other = round($revenue - $received - $fee - $shipping - $voucher, 2);
        } else {
            $other = 0.0;
        }

        $profit = ($revenue === null || $cost === null) ? null : round($revenue - $fee - $shipping - $voucher - $other - $cost, 2);

        return [
            'revenue' => $revenue,
            'fee' => $fee,
            'shipping' => $shipping,
            'voucher' => $voucher,
            'other' => $other,
            'cost' => $cost,
            'profit' => $profit,
            'margin' => ($profit !== null && $revenue) ? round($profit / $revenue * 100, 1) : null,
            'source' => match (true) {
                $manual => self::SOURCE_MANUAL,
                $payout !== null => self::SOURCE_PAYOUT,
                $order->finance_synced_at !== null => self::SOURCE_MARKETPLACE,
                default => self::SOURCE_ESTIMATE,
            },
            'fee_estimated' => $feeEstimated,
            'missing_cost' => $missingCost,
            'settlement' => $settlement,
            'payout' => $payout,
            'received' => $received,
        ];
    }

    /** Penjualan satu baris barang: harga satuan × jumlah − diskon baris. */
    public static function lineRevenue(ChannelOrderItem $item): ?float
    {
        return $item->unit_price === null ? null : round((float) $item->unit_price * $item->quantity - (float) ($item->discount_amount ?? 0), 2);
    }

    public function revenue(ChannelOrder $order): ?float
    {
        $items = $order->items;

        if ($items->isNotEmpty() && $items->every(fn (ChannelOrderItem $i) => $i->unit_price !== null)) {
            return round((float) $items->sum(fn (ChannelOrderItem $i) => self::lineRevenue($i)), 2);
        }

        return $order->subtotal_amount !== null ? (float) $order->subtotal_amount : null;
    }

    public static function sourceLabels(): array
    {
        return [
            self::SOURCE_PAYOUT => 'Dana cair',
            self::SOURCE_MARKETPLACE => 'Data marketplace',
            self::SOURCE_MANUAL => 'Isian manual',
            self::SOURCE_ESTIMATE => 'Perkiraan',
        ];
    }

    /** Voucher toko dari rincian dana marketplace, positif = ditanggung penjual. */
    private function marketplaceVoucher(ChannelOrder $order): float
    {
        $breakdown = is_array($order->finance_breakdown) ? $order->finance_breakdown : [];

        foreach (self::VOUCHER_KEYS as $key) {
            if (is_numeric($breakdown[$key] ?? null)) {
                return round(abs((float) $breakdown[$key]), 2);
            }
        }

        return 0.0;
    }

    /** Persen potongan dari pengaturan Ringkasan Bisnis (Laba Kotor), bila ada. */
    private function feePercent(ChannelOrder $order): float
    {
        $this->feePercents ??= AppSetting::marketplaceFees();
        $channel = str_replace('_', '', strtolower((string) $order->account?->channel));

        foreach ($this->feePercents as $marketplace => $percent) {
            $key = str_replace([' ', '_', '-'], '', strtolower((string) $marketplace));
            if ($channel !== '' && $key !== '' && (str_contains($key, $channel) || str_contains($channel, $key))) {
                return (float) $percent;
            }
        }

        return 0.0;
    }
}
