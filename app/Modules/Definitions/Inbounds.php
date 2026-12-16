<?php

namespace App\Modules\Definitions;

use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Barang masuk / penerimaan barang (modul inti). */
class Inbounds extends ModuleDefinition
{
    public function key(): string
    {
        return 'inbounds';
    }

    public function label(): string
    {
        return 'Barang Masuk';
    }

    public function description(): string
    {
        return 'Aturan dokumen penerimaan barang.';
    }

    public function order(): int
    {
        return 25;
    }

    public function settings(): array
    {
        return [
            Setting::boolean('inbounds.require_supplier', 'Wajib pilih pemasok')
                ->default(false)
                ->help('Dokumen barang masuk tidak bisa disimpan tanpa pemasok, supaya laporan per pemasok lengkap.'),
        ];
    }
}
