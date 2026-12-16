<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Multi gudang: stok per gudang, pindah stok, gudang pengirim. Lihat docs/MULTI-GUDANG.md. */
class Warehouses extends ModuleDefinition
{
    public function key(): string
    {
        return 'warehouses';
    }

    public function label(): string
    {
        return 'Multi Gudang';
    }

    public function description(): string
    {
        return 'Stok per gudang, pindah stok antar gudang, dan gudang pengirim pesanan.';
    }

    public function order(): int
    {
        return 45;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::MULTI_WAREHOUSE;
    }

    public function settingsAbility(): string
    {
        return 'warehouses.manage';
    }

    public function settings(): array
    {
        return [
            Setting::boolean('warehouses.auto_assign', 'Pilih gudang pengirim otomatis')
                ->default(true)
                ->help('Pesanan baru dikirim dari gudang pertama (gudang default dulu) yang stoknya cukup untuk seluruh pesanan. Bila dimatikan, semua pesanan masuk ke gudang default dan dipindah manual di Pesanan. Toko yang sumber stoknya satu gudang tetap dikirim dari gudang itu.'),
        ];
    }
}
