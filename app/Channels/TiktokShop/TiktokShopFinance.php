<?php

namespace App\Channels\TiktokShop;

use App\Channels\Data\OrderFinanceData;

/**
 * Rincian dana pesanan TikTok Shop (Finance API 202309:
 * GET /finance/202309/orders/{order_id}/statement_transactions).
 *
 * Nama kolom diambil dari dokumentasi Partner Center dan belum diuji ke API
 * sungguhan: periksa di sandbox sebelum dipakai untuk laporan resmi. Angka
 * potongan TikTok bertanda negatif; di sini dijadikan positif.
 *
 *   potongan   = −Σ fee_and_tax_amount (atau fee_amount)
 *   ongkir     = −Σ shipping_cost_amount
 *   dana masuk = Σ settlement_amount
 */
final class TiktokShopFinance
{
    /** @param  array<string, mixed>  $data  isi "data" dari TikTok */
    public static function map(array $data): ?OrderFinanceData
    {
        $transactions = array_values(array_filter($data['statement_transactions'] ?? [], 'is_array'));

        if ($transactions === []) {
            return null;
        }

        $sum = fn (array $keys) => array_reduce($transactions, function (?float $carry, array $tx) use ($keys) {
            foreach ($keys as $key) {
                if (is_numeric($tx[$key] ?? null)) {
                    return ($carry ?? 0.0) + (float) $tx[$key];
                }
            }

            return $carry;
        });

        $settlement = $sum(['settlement_amount']);
        $fee = $sum(['fee_and_tax_amount', 'fee_amount']);
        $shipping = $sum(['shipping_cost_amount']);

        $breakdown = [];
        foreach ($transactions as $tx) {
            foreach (self::numericLeaves($tx['fee_tax_breakdown'] ?? []) as $key => $value) {
                $breakdown[$key] = self::money(((float) ($breakdown[$key] ?? 0)) + $value);
            }
        }

        foreach (['revenue_amount' => ['revenue_amount'], 'settlement_amount' => ['settlement_amount'], 'shipping_cost_amount' => ['shipping_cost_amount']] as $label => $keys) {
            $value = $sum($keys);
            if ($value !== null) {
                $breakdown[$label] = self::money($value);
            }
        }

        return new OrderFinanceData(
            $fee === null ? null : self::money(abs($fee)),
            $shipping === null ? null : self::money(-$shipping),
            $settlement === null ? null : self::money($settlement),
            $breakdown,
        );
    }

    /** @return array<string, float> hanya angka yang namanya berakhiran _amount */
    private static function numericLeaves(mixed $node, string $prefix = ''): array
    {
        if (! is_array($node)) {
            return [];
        }

        $out = [];

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $out += self::numericLeaves($value, $prefix);
            } elseif (is_string($key) && str_ends_with($key, '_amount') && is_numeric($value)) {
                $out[$prefix.$key] = (float) $value;
            }
        }

        return $out;
    }

    private static function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }
}
