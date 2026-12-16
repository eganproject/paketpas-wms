<?php

namespace App\Channels\Contracts;

/**
 * Driver yang daftar pesanannya tidak membawa nomor resi (Shopee): resi
 * harus diminta sendiri per pesanan. Tarik pesanan berkala memakai ini untuk
 * melengkapi resi pesanan yang sudah diatur kirimnya tetapi belum beresi di
 * Paketpas, supaya pesanan tetap sampai ke QC Kemas walau push webhook
 * terlewat atau belum disetel.
 */
interface FetchesTrackingSeparately
{
    /**
     * Status asli marketplace (channel_orders.external_status) yang biasanya
     * sudah punya resi.
     *
     * @return list<string>
     */
    public function statusesWithTracking(): array;
}
