<?php

namespace App\Modules\Definitions;

use App\Models\AppSetting;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Pesanan marketplace & pengiriman (modul inti). */
class Orders extends ModuleDefinition
{
    public function key(): string
    {
        return 'orders';
    }

    public function label(): string
    {
        return 'Pesanan & Pengiriman';
    }

    public function description(): string
    {
        return 'Aturan pesanan toko marketplace dan penjualan manual.';
    }

    public function order(): int
    {
        return 10;
    }

    public function settings(): array
    {
        return [
            Setting::integer(AppSetting::NORMAL_SHIP_DAYS, 'Batas kirim cadangan')
                ->default((int) AppSetting::DEFAULTS[AppSetting::NORMAL_SHIP_DAYS])
                ->min(0)->max(30)->suffix('hari')
                ->help('Hanya untuk pesanan yang tidak membawa batas kirim dari marketplace (mis. Penjualan Manual): harus dikirim paling lambat sekian hari setelah dibayar. Pesanan Shopee/TikTok selalu memakai batas kirim dari marketplace. Pesanan Instan/same day tetap hari yang sama. 0 = hari yang sama.'),
            Setting::boolean('orders.scan_allow_quantity', 'QC Kemas: boleh isi jumlah sekaligus')
                ->default(true)
                ->help('Bila dimatikan, setiap barang harus discan satu per satu saat QC kemas, supaya jumlahnya pasti dihitung fisik.'),
        ];
    }
}
