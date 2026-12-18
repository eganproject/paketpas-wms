<?php

namespace App\Modules\Definitions;

use App\Automation\Automations;
use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/**
 * Restock otomatis (butuh modul Pembelian). Lihat docs/OTOMATISASI.md.
 * Membuat draf PO; tidak pernah memesan sendiri ke pemasok.
 */
class AutoRestock extends ModuleDefinition
{
    public const ENABLED = 'auto_restock.enabled';

    public function key(): string
    {
        return 'auto_restock';
    }

    public function label(): string
    {
        return 'Otomatisasi: Restock Otomatis';
    }

    public function description(): string
    {
        return 'Tiap pagi (06.00 WIB) barang dan bahan yang stoknya di bawah minimum dibuatkan draf PO ke pemasok langganannya. Draf tetap harus diperiksa dan dipesan oleh orang.';
    }

    public function order(): int
    {
        return 90;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::PURCHASING;
    }

    public function settings(): array
    {
        return [
            Setting::boolean(self::ENABLED, 'Nyalakan restock otomatis')
                ->help('Pemasok langganan = pemasok PO terakhir barang itu, atau pemasok Barang Masuk terakhirnya bila belum pernah di-PO. Barang tanpa pemasok dilewati dan disebut di laporan harian. Jumlah = kekurangan dari stok minimum atau dari perkiraan penjualan, mana yang lebih besar, dikurangi yang sudah dipesan. Bila modul Prediksi Restock & Stok Mati aktif, barang yang diramal habis sebelum kiriman pemasok tiba ikut dipesan, dengan jumlah dan waktu tunggu dari pengaturan Prediksi Stok (dua isian di bawah hanya untuk bahan baku).'),
            Setting::integer('auto_restock.lookback_days', 'Rata-rata penjualan dari')
                ->default(30)->min(7)->max(180)->suffix('hari terakhir')->requires(self::ENABLED),
            Setting::integer('auto_restock.cover_days', 'Pesan untuk kebutuhan')
                ->default(14)->min(1)->max(180)->suffix('hari')->requires(self::ENABLED)
                ->help('Contoh: laku 5 per hari dan diisi 14 hari = stok sasaran 70.'),
            Setting::boolean('auto_restock.include_materials', 'Ikut pesan bahan baku')
                ->default(true)->requires(self::ENABLED)
                ->help('Hanya bila modul Bahan Baku aktif. Bahan yang di bawah stok minimum, termasuk kebutuhan rencana produksi yang belum dikeluarkan.'),
            Setting::boolean('auto_restock.skip_produced', 'Barang yang punya resep diproduksi, bukan dibeli')
                ->default(true)->requires(self::ENABLED)
                ->help('Bila modul Produksi aktif, barang jadi yang punya resep (BOM) diserahkan ke Perencanaan Produksi dan tidak di-PO.'),
        ];
    }

    public function saved(array $changed): void
    {
        Automations::kickIfEnabled($this->key(), $changed);
    }
}
