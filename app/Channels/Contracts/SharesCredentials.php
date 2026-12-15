<?php

namespace App\Channels\Contracts;

use App\Models\ChannelAccount;

/**
 * Driver yang satu tokennya dipakai beberapa toko sekaligus (TikTok Shop:
 * satu otorisasi akun penjual bisa mencakup beberapa toko). Perbaruan token
 * dikunci per kelompok dan hasilnya disimpan ke semua toko sekelompok,
 * supaya refresh token yang sama tidak dipakai dua kali.
 */
interface SharesCredentials
{
    /** Kunci kelompok token toko ini, null bila toko tidak berbagi token. */
    public function credentialGroup(ChannelAccount $account): ?string;
}
