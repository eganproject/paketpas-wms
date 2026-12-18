<?php

namespace App\Claims;

use App\Accounting\JournalPoster;
use App\Models\MarketplaceClaim;

/**
 * Jurnal dana klaim yang diterima (modul Akuntansi menyala):
 *
 *   Piutang Marketplace (klaim ke marketplace, dana masuk saldo penjual)
 *   atau Kas & Bank (klaim ke kurir)       D  dana diterima
 *       Pendapatan Klaim & Ganti Rugi      K  dana diterima
 *
 * Barang yang hilang sudah keluar dari persediaan saat pesanan dikirim
 * (HPP), jadi klaim tidak menyentuh persediaan. Idempoten: status selain
 * "Dana diterima" menghapus jurnalnya.
 */
class ClaimJournal
{
    public const PURPOSE = 'claim_received';

    public function __construct(private readonly JournalPoster $poster) {}

    public function sync(MarketplaceClaim $claim): void
    {
        if (! JournalPoster::enabled()) {
            return;
        }

        $amount = round((float) $claim->received_amount, 2);

        if ($claim->status !== MarketplaceClaim::STATUS_PAID || $amount <= 0) {
            $this->poster->reverse($claim, self::PURPOSE);

            return;
        }

        $debit = $claim->party === 'courier' ? 'cash' : 'marketplace_receivable';
        $label = MarketplaceClaim::TYPES[$claim->type] ?? $claim->type;

        $this->poster->post($claim, $claim->received_date ?? today(), "Dana klaim {$claim->code} ({$label})", [
            ['account' => $debit, 'debit' => $amount, 'credit' => 0, 'memo' => $claim->external_order_id ?: $claim->tracking_number],
            ['account' => 'claim_income', 'debit' => 0, 'credit' => $amount],
        ], self::PURPOSE);
    }
}
