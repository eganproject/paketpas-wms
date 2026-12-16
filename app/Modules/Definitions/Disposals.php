<?php

namespace App\Modules\Definitions;

use App\Models\AppSetting;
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
        return 'Barang Rusak';
    }

    public function description(): string
    {
        return 'Penanganan barang rusak dan retur ke pemasok.';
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
                ->help('Barang yang dikirim balik ke pemasok dan belum ada penggantinya ditandai terlambat di Beranda dan Barang Rusak.'),
        ];
    }
}
