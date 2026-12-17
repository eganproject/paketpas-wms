<?php

namespace App\Support;

/**
 * Nama Indonesia untuk kode teknis sinkron marketplace (pekerjaan, pemicu,
 * status) yang tampil di halaman Toko Marketplace dan Riwayat Sinkron.
 * Kode yang belum dikenal tetap ditampilkan apa adanya.
 */
class ChannelLabels
{
    public const OPERATIONS = [
        'orders_pull' => 'Tarik pesanan',
        'stock_push' => 'Kirim stok',
        'listings_pull' => 'Tarik katalog',
        'returns_pull' => 'Tarik retur',
        'price_push' => 'Kirim harga',
        'finance_pull' => 'Tarik rincian dana',
        'listing_copy' => 'Salin / terbitkan produk',
        'payouts_pull' => 'Tarik dana pencairan',
    ];

    public const TRIGGERS = [
        'schedule' => 'terjadwal',
        'scheduled' => 'terjadwal',
        'webhook' => 'notifikasi toko',
        'manual' => 'manual',
        'retry' => 'ulang',
        'allocation' => 'alokasi berubah',
        'price_change' => 'harga berubah',
        'recipe' => 'resep paket berubah',
    ];

    public const STATUSES = [
        'running' => 'Berjalan',
        'success' => 'Berhasil',
        'partial' => 'Sebagian',
        'failed' => 'Gagal',
        'throttled' => 'Ditahan (batas panggilan)',
        'skipped' => 'Dilewati',
    ];

    public const ENVIRONMENTS = [
        'live' => 'Live',
        'sandbox' => 'Uji coba (sandbox)',
        'test' => 'Uji coba',
    ];

    public static function operation(?string $code): string
    {
        return self::OPERATIONS[$code] ?? (string) $code;
    }

    public static function trigger(?string $code): string
    {
        return self::TRIGGERS[$code] ?? (string) $code;
    }

    public static function status(?string $code): string
    {
        return self::STATUSES[$code] ?? (string) $code;
    }

    public static function environment(?string $code): string
    {
        return self::ENVIRONMENTS[$code] ?? (string) $code;
    }
}
