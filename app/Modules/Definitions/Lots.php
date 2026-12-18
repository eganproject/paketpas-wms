<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Batch & kedaluwarsa, metode keluar FIFO/FEFO/LIFO. Lihat docs/BATCH-KEDALUWARSA.md. */
class Lots extends ModuleDefinition
{
    public function key(): string
    {
        return 'lots';
    }

    public function label(): string
    {
        return 'Batch & Kedaluwarsa';
    }

    public function description(): string
    {
        return 'Kode batch dan tanggal kedaluwarsa, metode stok keluar (FIFO, FEFO, LIFO), dan metode HPP persediaan.';
    }

    public function order(): int
    {
        return 47;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::LOTS;
    }

    public function settingsAbility(): string
    {
        return 'lots.manage';
    }

    public function settings(): array
    {
        return [
            Setting::select('lots.method', 'Metode stok keluar', [
                'fifo' => 'FIFO: yang masuk duluan keluar duluan',
                'fefo' => 'FEFO: yang kedaluwarsa duluan keluar duluan',
                'lifo' => 'LIFO: yang masuk terakhir keluar duluan',
            ])
                ->default('fifo')
                ->section('Metode')
                ->help('Menentukan batch mana yang dipotong saat barang keluar (pesanan, barang keluar, pindah stok, opname) bila petugas tidak memilih batch, dan urutan saran batch di packing list. Batch yang sudah kedaluwarsa selalu diambil paling akhir. FEFO cocok untuk makanan, kosmetik, obat. LIFO hanya mengatur urutan ambil: LIFO tidak diakui PSAK 14 maupun aturan pajak Indonesia untuk menilai persediaan, jadi bila LIFO dipilih HPP tetap rata-rata bergerak.'),
            Setting::select('lots.costing', 'Metode HPP persediaan', [
                'average' => 'Rata-rata bergerak',
                'lot' => 'Ikuti batch yang keluar (FIFO/FEFO)',
            ])
                ->default('average')
                ->section('Metode')
                ->help('Rata-rata bergerak: HPP satu harga rata-rata per barang. Ikuti batch: setiap batch menyimpan harga pokoknya (harga PO, HPP produksi), dan HPP penjualan serta jurnal persediaan memakai harga batch yang benar-benar keluar. Tidak berlaku bila metode stok keluar LIFO.'),
            Setting::boolean('lots.require_inbound', 'Wajib isi kode batch saat barang masuk')
                ->default(false)
                ->section('Barang masuk')
                ->help('Bila mati, baris tanpa kode batch memakai nomor dokumen barang masuk sebagai kode batch.'),
            Setting::boolean('lots.require_expiry', 'Wajib isi tanggal kedaluwarsa saat barang masuk')
                ->default(false)
                ->section('Barang masuk')
                ->help('Nyalakan bila semua barang Anda punya tanggal kedaluwarsa (makanan, kosmetik). Diperlukan agar FEFO bekerja.'),
            Setting::integer('lots.near_expiry_days', 'Peringatan mendekati kedaluwarsa')
                ->default(30)
                ->min(1)
                ->max(730)
                ->suffix('hari')
                ->section('Peringatan')
                ->help('Batch yang kedaluwarsa dalam jumlah hari ini ditandai "Segera kedaluwarsa" di menu Batch & Kedaluwarsa, detail barang, dan dasbor.'),
        ];
    }
}
