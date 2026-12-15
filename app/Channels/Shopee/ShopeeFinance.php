<?php

namespace App\Channels\Shopee;

use App\Channels\Data\OrderFinanceData;

/**
 * Rincian dana pesanan Shopee (v2.payment.get_escrow_detail → order_income).
 *
 * Nama kolom diambil dari dokumentasi Shopee Open Platform dan belum diuji
 * ke API sungguhan: periksa di sandbox sebelum dipakai untuk laporan resmi.
 *
 *   potongan   = commission_fee + service_fee + seller_transaction_fee
 *                + order_ams_commission_fee (afiliasi)
 *   ongkir     = −final_shipping_fee (negatif di Shopee = dibayar penjual)
 *   dana masuk = escrow_amount
 */
final class ShopeeFinance
{
    public const PATH = '/api/v2/payment/get_escrow_detail';

    private const FEES = ['commission_fee', 'service_fee', 'seller_transaction_fee', 'order_ams_commission_fee'];

    private const BREAKDOWN = [
        'commission_fee', 'service_fee', 'seller_transaction_fee', 'order_ams_commission_fee',
        'final_shipping_fee', 'actual_shipping_fee', 'buyer_paid_shipping_fee', 'shopee_shipping_rebate',
        'voucher_from_seller', 'seller_discount', 'escrow_amount',
    ];

    /** @param  array<string, mixed>  $response  isi "response" dari Shopee */
    public static function map(array $response): ?OrderFinanceData
    {
        $income = $response['order_income'] ?? null;

        if (! is_array($income) || ! array_key_exists('escrow_amount', $income)) {
            return null;
        }

        $fee = 0.0;
        $hasFee = false;

        foreach (self::FEES as $key) {
            if (is_numeric($income[$key] ?? null)) {
                $fee += abs((float) $income[$key]);
                $hasFee = true;
            }
        }

        $shipping = is_numeric($income['final_shipping_fee'] ?? null) ? -(float) $income['final_shipping_fee'] : null;

        $breakdown = [];
        foreach (self::BREAKDOWN as $key) {
            if (is_numeric($income[$key] ?? null)) {
                $breakdown[$key] = self::money((float) $income[$key]);
            }
        }

        return new OrderFinanceData(
            $hasFee ? self::money($fee) : null,
            $shipping === null ? null : self::money($shipping),
            is_numeric($income['escrow_amount']) ? self::money((float) $income['escrow_amount']) : null,
            $breakdown,
        );
    }

    private static function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }
}
