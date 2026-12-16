<?php

namespace App\Channels\Data;

/**
 * Hasil label massal satu toko.
 *
 *  - files    PDF yang didapat, masing-masing dengan pesanan yang ada di
 *             dalamnya (TikTok: satu pesanan per berkas; Shopee: satu
 *             berkas untuk sampai 50 pesanan).
 *  - pending  pesanan yang labelnya belum siap / belum kebagian jatah
 *             panggilan: coba lagi sebentar lagi.
 *  - failed   pesanan yang ditolak marketplace, dengan alasannya.
 */
final class LabelBatch
{
    /**
     * @param  list<array{orders: list<string>, pdf: string}>  $files
     * @param  list<string>  $pending
     * @param  array<string, string>  $failed
     */
    public function __construct(
        public readonly array $files = [],
        public readonly array $pending = [],
        public readonly array $failed = [],
    ) {}
}
