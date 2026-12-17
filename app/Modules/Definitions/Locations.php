<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Lokasi rak: stok per rak/bin di dalam gudang. Lihat docs/LOKASI-RAK.md. */
class Locations extends ModuleDefinition
{
    public function key(): string
    {
        return 'locations';
    }

    public function label(): string
    {
        return 'Lokasi Rak';
    }

    public function description(): string
    {
        return 'Kode lokasi rak per gudang, putaway, saran lokasi ambil, dan opname per rak.';
    }

    public function order(): int
    {
        return 46;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::LOCATIONS;
    }

    public function settingsAbility(): string
    {
        return 'locations.manage';
    }

    public function settings(): array
    {
        return [
            Setting::boolean('locations.require_inbound', 'Wajib pilih lokasi saat barang masuk')
                ->default(false)
                ->help('Setiap baris Barang Masuk harus diberi lokasi rak, jadi barangnya langsung tercatat di rak saat disetujui. Bila mati, barang tanpa lokasi masuk ke antrean Putaway.'),
            Setting::select('locations.pick_strategy', 'Urutan lokasi ambil', [
                'fewest' => 'Stok paling sedikit dulu (rak cepat kosong)',
                'sequence' => 'Urutan jalur ambil (urutan rak, lalu kode)',
                'most' => 'Stok paling banyak dulu (sekali ambil)',
            ])
                ->default('fewest')
                ->help('Dipakai untuk saran lokasi di packing list dan untuk memotong stok lokasi saat barang keluar tanpa memilih lokasi.'),
        ];
    }
}
