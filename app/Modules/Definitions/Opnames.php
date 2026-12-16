<?php

namespace App\Modules\Definitions;

use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Stok opname (modul inti). */
class Opnames extends ModuleDefinition
{
    public function key(): string
    {
        return 'opnames';
    }

    public function label(): string
    {
        return 'Stok Opname';
    }

    public function description(): string
    {
        return 'Aturan sesi hitung fisik.';
    }

    public function order(): int
    {
        return 36;
    }

    public function settings(): array
    {
        return [
            Setting::boolean('opnames.require_all_counted', 'Semua barang wajib dihitung sebelum diajukan')
                ->default(false)
                ->help('Bila mati, sesi boleh diajukan walau sebagian barang belum dihitung (yang belum dihitung tidak diubah).'),
        ];
    }
}
