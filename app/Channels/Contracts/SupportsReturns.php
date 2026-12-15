<?php

namespace App\Channels\Contracts;

use App\Channels\Data\ChannelReturnData;
use App\Models\ChannelAccount;
use Carbon\CarbonInterface;

/**
 * Driver yang bisa membaca retur marketplace. Hanya membaca: menyiapkan
 * dokumen retur gudang dikerjakan App\Channels\ChannelReturnLinker.
 */
interface SupportsReturns
{
    /** Rentang waktu pengajuan terpanjang untuk satu panggilan daftar retur. */
    public function returnWindowDays(): int;

    /**
     * Satu halaman retur dalam rentang waktu. Kursor bebas bentuk milik
     * driver (nomor halaman Shopee, page_token TikTok); null = halaman pertama.
     *
     * @return array{returns: list<ChannelReturnData>, next: ?string}  next null = halaman terakhir
     */
    public function fetchReturns(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): array;

    /** Keadaan terbaru satu retur (status, resi retur), null bila tidak ada. */
    public function fetchReturn(ChannelAccount $account, string $returnId): ?ChannelReturnData;
}
