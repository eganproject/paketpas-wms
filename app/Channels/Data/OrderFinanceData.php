<?php

namespace App\Channels\Data;

/**
 * Rincian keuangan satu pesanan dari marketplace, dalam angka positif:
 * potongan marketplace, ongkir yang ditanggung penjual (negatif = penjual
 * untung dari subsidi ongkir), dan dana yang diterima penjual.
 */
final class OrderFinanceData
{
    /**
     * @param  array<string, string>  $breakdown  nama komponen => angka (hanya angka, tanpa data pembeli)
     */
    public function __construct(
        public readonly ?string $feeAmount,
        public readonly ?string $shippingCost,
        public readonly ?string $settlementAmount,
        public readonly array $breakdown = [],
    ) {}
}
