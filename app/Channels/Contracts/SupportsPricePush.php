<?php

namespace App\Channels\Contracts;

use App\Channels\Data\PriceUpdate;
use App\Channels\Data\StockPushResult;
use App\Models\ChannelAccount;

/**
 * Driver yang bisa mengubah harga jual di toko. Lapisan bersama
 * (PushChannelPrices) yang memilih listing yang berubah, menahan harga di
 * bawah batas bawah, dan membatasi laju; driver hanya menerjemahkan.
 * Aturan galat sama dengan ChannelDriver::pushStock().
 */
interface SupportsPricePush
{
    /** Jumlah listing maksimal per panggilan pushPrices(). */
    public function maxPriceBatch(): int;

    /**
     * Hasil per listing, dengan kunci PriceUpdate::$listingId.
     *
     * @param  list<PriceUpdate>  $updates
     * @return array<int, StockPushResult>
     */
    public function pushPrices(ChannelAccount $account, array $updates): array;
}
