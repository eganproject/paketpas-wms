<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/**
 * Prediksi Restock & Stok Mati (modul berbayar stock_forecast). Lihat
 * docs/PREDIKSI-STOK.md. Angka-angka ini juga dipakai Restock Otomatis
 * (draf PO) dan laporan harian bila modulnya terbuka.
 */
class StockForecast extends ModuleDefinition
{
    public const LOOKBACK = 'stock_forecast.lookback_days';

    public const LEAD_TIME = 'stock_forecast.lead_time_days';

    public const SAFETY = 'stock_forecast.safety_days';

    public const COVER = 'stock_forecast.cover_days';

    public const DEAD_DAYS = 'stock_forecast.dead_days';

    public function key(): string
    {
        return 'stock_forecast';
    }

    public function label(): string
    {
        return 'Prediksi Restock & Stok Mati';
    }

    public function description(): string
    {
        return 'Cara menghitung kapan stok habis, kapan harus pesan, berapa yang dipesan, dan kapan barang dianggap stok mati.';
    }

    public function order(): int
    {
        return 47;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::STOCK_FORECAST;
    }

    public function settings(): array
    {
        return [
            Setting::integer(self::LOOKBACK, 'Kecepatan jual dihitung dari')
                ->default(30)->min(7)->max(180)->suffix('hari terakhir')
                ->help('Rata-rata unit terjual per hari. Bila 7 hari terakhir lebih cepat dari rata-rata ini, dipakai nilai tengah keduanya supaya lonjakan penjualan cepat terbaca.'),
            Setting::integer(self::LEAD_TIME, 'Waktu tunggu pemasok')
                ->default(7)->min(0)->max(120)->suffix('hari')
                ->help('Dari PO dikirim sampai barang tiba di gudang. Barang harus dipesan paling lambat sekian hari sebelum stoknya habis.'),
            Setting::integer(self::SAFETY, 'Stok pengaman')
                ->default(3)->min(0)->max(60)->suffix('hari penjualan')
                ->help('Cadangan untuk penjualan yang tiba-tiba naik atau pemasok yang terlambat.'),
            Setting::integer(self::COVER, 'Sekali pesan untuk kebutuhan')
                ->default(14)->min(1)->max(180)->suffix('hari')
                ->help('Saran pesan = penjualan selama (waktu tunggu + stok pengaman + hari ini), dikurangi stok tersedia dan yang sudah dipesan. Contoh: laku 5/hari, 7 + 3 + 14 hari = stok sasaran 120.'),
            Setting::integer(self::DEAD_DAYS, 'Tandai stok mati bila tidak laku')
                ->default(60)->min(14)->max(365)->suffix('hari')
                ->help('Barang yang masih punya stok tetapi tidak terjual selama sekian hari. Barang baru yang belum pernah laku dihitung dari tanggal dibuat.'),
        ];
    }
}
