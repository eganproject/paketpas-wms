<?php

namespace App\Modules\Definitions;

use App\Models\AppSetting;
use App\Models\DamagedDisposal;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Barang rusak, retur ke pemasok (modul inti). */
class Disposals extends ModuleDefinition
{
    public function key(): string
    {
        return 'disposals';
    }

    public function label(): string
    {
        return 'Stok Karantina';
    }

    public function description(): string
    {
        return 'Barang rusak di karantina: buang, rakit ulang, perbaiki, atau retur ke pemasok.';
    }

    public function order(): int
    {
        return 40;
    }

    public function settings(): array
    {
        return [
            Setting::integer(AppSetting::SUPPLIER_RETURN_ALERT_DAYS, 'Retur pemasok dianggap terlambat setelah')
                ->default((int) AppSetting::DEFAULTS[AppSetting::SUPPLIER_RETURN_ALERT_DAYS])
                ->min(1)->max(365)->suffix('hari')
                ->help('Barang yang dikirim balik ke pemasok dan belum ada penggantinya ditandai terlambat di Beranda dan Stok Karantina.'),
            Setting::integer(DamagedDisposal::SETTING_QUARANTINE_ALERT_DAYS, 'Barang karantina perlu diputuskan setelah')
                ->default(DamagedDisposal::QUARANTINE_ALERT_DAYS)
                ->min(1)->max(365)->suffix('hari')
                ->help('Barang yang ditahan di karantina lebih lama dari ini ditandai "Perlu diputuskan": dibuang, dirakit ulang, diperbaiki, atau diretur.'),
            Setting::boolean(DamagedDisposal::SETTING_QC_DAMAGE_INSTANT, 'Temuan rusak saat QC langsung masuk karantina')
                ->default(true)
                ->help('Menyala: tombol Rusak di QC Kemas langsung memindah unit ke karantina. Mati: dokumennya diajukan dulu dan menunggu penyetuju (kecuali yang menekan memang penyetuju).'),
        ];
    }
}
