<?php

namespace App\Modules\Definitions;

use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Penyesuaian stok (modul inti). */
class Adjustments extends ModuleDefinition
{
    public function key(): string
    {
        return 'adjustments';
    }

    public function label(): string
    {
        return 'Penyesuaian Stok';
    }

    public function description(): string
    {
        return 'Aturan koreksi stok di luar opname.';
    }

    public function order(): int
    {
        return 35;
    }

    public function settings(): array
    {
        return [
            Setting::boolean('adjustments.require_note', 'Wajib isi catatan')
                ->default(false)
                ->help('Selain alasan, penyesuaian stok wajib diberi catatan penjelasan.'),
        ];
    }
}
