<?php

namespace App\Modules\Definitions;

use App\Access\FieldGroup;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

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

    public function settings(): array
    {
        return [
            Setting::select('products.volume_unit', 'Satuan volume', [
                'cbm' => 'CBM / m³',
                'liter' => 'Liter (dm³)',
                'cm3' => 'cm³',
                'cft' => 'Kaki kubik (ft³)',
            ])
                ->default('cbm')
                ->help('Satuan tampilan total volume di Barang Masuk, PO, Pindah Stok, Barang Keluar, Pesanan, detail barang, dan kapasitas rak. Data tetap disimpan dalam cm, jadi satuan bisa diganti kapan saja.'),
            Setting::select('products.weight_unit', 'Satuan berat', [
                'kg' => 'Kilogram (kg)',
                'gram' => 'Gram (g)',
                'ton' => 'Ton',
            ])
                ->default('kg')
                ->help('Satuan tampilan total berat dan kapasitas berat rak. Isian berat per barang tetap dalam gram.'),
            Setting::integer('products.volumetric_divisor', 'Pembagi berat volumetrik')
                ->default(\App\Support\Measure::DEFAULT_DIVISOR)
                ->min(1000)
                ->max(10000)
                ->help('Berat volumetrik = Panjang × Lebar × Tinggi (cm) ÷ angka ini, dalam kg. Kebanyakan kurir memakai 6000 (JNE, J&T, SiCepat, SPX); sebagian kargo memakai 4000 atau 5000. Berat yang ditagih kurir adalah yang lebih besar antara berat asli dan berat volumetrik.'),
        ];
    }

    public function sensitiveFields(): array
    {
        return [
            'cost' => FieldGroup::make('HPP / harga modal', [
                'cost', 'hpp', 'unit_cost', 'cost_total', 'total_cost', 'stock_value', 'idle_stock_value',
                // Bahan baku & produksi: HPP resep, nilai bahan keluar/kembali/terpakai, WIP.
                'standard_cost', 'last_unit_cost', 'material_cost', 'issued_cost', 'returned_cost',
                'consumed_cost', 'cost_after', 'wip_value',
            ])->description('HPP per barang dan bahan, total HPP, nilai stok, dan nilai barang dalam proses.'),
        ];
    }
}
