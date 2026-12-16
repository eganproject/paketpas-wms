<?php

namespace App\Modules\Definitions;

use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Penerimaan retur (modul inti). */
class Returns extends ModuleDefinition
{
    public function key(): string
    {
        return 'returns';
    }

    public function label(): string
    {
        return 'Retur';
    }

    public function description(): string
    {
        return 'Aturan penerimaan barang retur dari pembeli.';
    }

    public function order(): int
    {
        return 38;
    }

    public function settings(): array
    {
        return [
            Setting::boolean('returns.require_reason', 'Wajib pilih alasan retur')
                ->default(false)
                ->help('Berlaku di Dokumen Retur dan Stasiun Retur; laporan alasan retur jadi lengkap.'),
        ];
    }
}
