<?php

namespace App\Modules\Definitions;

use App\Automation\Automations;
use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Perencanaan produksi otomatis (butuh modul Produksi). Lihat docs/OTOMATISASI.md. */
class ProductionPlanning extends ModuleDefinition
{
    public const ENABLED = 'production_planning.enabled';

    public function key(): string
    {
        return 'production_planning';
    }

    public function label(): string
    {
        return 'Otomatisasi: Perencanaan Produksi';
    }

    public function description(): string
    {
        return 'Tiap pagi (06.00 WIB) barang jadi yang punya resep dan stoknya menipis dihitung kebutuhan produksi dan bahannya, lalu dibuatkan satu draf Perintah Produksi.';
    }

    public function order(): int
    {
        return 91;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::PRODUCTION;
    }

    public function settings(): array
    {
        return [
            Setting::boolean(self::ENABLED, 'Nyalakan perencanaan produksi')
                ->help('Jumlah = kekurangan dari stok minimum atau dari perkiraan penjualan, mana yang lebih besar, dikurangi yang sudah direncanakan/diproduksi, dibulatkan ke kelipatan hasil resep. Bahan yang kurang dicatat di draf.'),
            Setting::integer('production_planning.lookback_days', 'Rata-rata penjualan dari')
                ->default(30)->min(7)->max(180)->suffix('hari terakhir')->requires(self::ENABLED),
            Setting::integer('production_planning.cover_days', 'Produksi untuk kebutuhan')
                ->default(14)->min(1)->max(180)->suffix('hari')->requires(self::ENABLED),
        ];
    }

    public function saved(array $changed): void
    {
        Automations::kickIfEnabled($this->key(), $changed);
    }
}
