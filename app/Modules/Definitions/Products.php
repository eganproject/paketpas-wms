<?php

namespace App\Modules\Definitions;

use App\Access\FieldGroup;
use App\Modules\ModuleDefinition;

/** Barang & stok (modul inti): pemilik data sensitif HPP. */
class Products extends ModuleDefinition
{
    public function key(): string
    {
        return 'products';
    }

    public function label(): string
    {
        return 'Barang & Stok';
    }

    public function order(): int
    {
        return 20;
    }

    public function sensitiveFields(): array
    {
        return [
            'cost' => FieldGroup::make('HPP / harga modal', [
                'cost', 'hpp', 'unit_cost', 'cost_total', 'total_cost', 'stock_value', 'idle_stock_value',
            ])->description('HPP per barang, total HPP, dan nilai stok.'),
        ];
    }
}
