<?php

namespace App\Support;

/**
 * Ukuran label QR koli. Label koli lebih besar dari label SKU karena memuat
 * kode koli, barang, isi, koli ke berapa, dan asal penerimaannya, dan
 * ditempel di kardus. Semua ukuran dalam milimeter.
 */
class CartonLabelLayout
{
    public const DEFAULT = 'thermal-100x75';

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'thermal-100x75' => [
                'label' => 'Thermal 100 × 75 mm',
                'hint' => 'Printer label resi (4 inci). Satu label per lembar, QR besar mudah discan dari jauh.',
                'sheet' => false, 'width' => 100, 'height' => 75,
                'font' => 8, 'code_font' => 13, 'name_chars' => 30, 'pad' => 3,
            ],
            'thermal-100x50' => [
                'label' => 'Thermal 100 × 50 mm',
                'hint' => 'Printer label resi (4 inci), label lebih pendek.',
                'sheet' => false, 'width' => 100, 'height' => 50,
                'font' => 7, 'code_font' => 11, 'name_chars' => 30, 'pad' => 2.5,
            ],
            'a4-8' => [
                'label' => 'A4 – 8 label (2 × 4)',
                'hint' => 'Kertas stiker A4 atau kertas biasa lalu digunting dan dilakban ke koli.',
                'sheet' => true, 'cols' => 2, 'rows' => 4, 'margin_x' => 8, 'margin_y' => 10,
                'font' => 7.5, 'code_font' => 12, 'name_chars' => 26, 'pad' => 3,
            ],
        ];
    }

    /**
     * Ukuran tambahan khusus label lokasi rak: label kecil untuk ditempel di
     * tepi rak/bin, di rol thermal umum atau lembar stiker A4.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function rackOnly(): array
    {
        return [
            'thermal-50x30' => [
                'label' => 'Thermal 50 × 30 mm',
                'hint' => 'Rol label barang biasa; cukup untuk kode lokasi di tepi rak.',
                'sheet' => false, 'width' => 50, 'height' => 30,
                'font' => 5.5, 'code_font' => 6, 'name_chars' => 22, 'pad' => 1.5,
            ],
            'thermal-75x50' => [
                'label' => 'Thermal 75 × 50 mm',
                'hint' => 'Label rak sedang, kode besar terbaca dari lorong.',
                'sheet' => false, 'width' => 75, 'height' => 50,
                'font' => 6.5, 'code_font' => 10, 'name_chars' => 26, 'pad' => 2.5,
            ],
            'a4-14' => [
                'label' => 'A4 – 14 label (2 × 7)',
                'hint' => 'Strip panjang ±97 × 39 mm untuk tepi rak.',
                'sheet' => true, 'cols' => 2, 'rows' => 7, 'margin_x' => 8, 'margin_y' => 10,
                'font' => 6.5, 'code_font' => 10, 'name_chars' => 30, 'pad' => 2.5,
            ],
            'a4-21' => [
                'label' => 'A4 – 21 label (3 × 7)',
                'hint' => 'Label kecil ±65 × 39 mm untuk bin.',
                'sheet' => true, 'cols' => 3, 'rows' => 7, 'margin_x' => 8, 'margin_y' => 10,
                'font' => 5.5, 'code_font' => 7, 'name_chars' => 22, 'pad' => 2,
            ],
        ];
    }

    /** Semua ukuran yang bisa dipakai label lokasi rak. */
    public static function forLocations(): array
    {
        return self::all() + self::rackOnly();
    }

    /** @return array<string, mixed> */
    public static function get(?string $key, bool $locations = false): array
    {
        $all = $locations ? self::forLocations() : self::all();
        $key = isset($all[$key]) ? $key : self::DEFAULT;
        $layout = $all[$key] + ['key' => $key];

        if ($layout['sheet']) {
            $layout['page_width'] = 210;
            $layout['page_height'] = 297;
            $layout['width'] = floor((210 - 2 * $layout['margin_x']) / $layout['cols'] * 100) / 100;
            $layout['height'] = floor((297 - 2 * $layout['margin_y']) / $layout['rows'] * 100) / 100;
        } else {
            $layout['cols'] = 1;
            $layout['rows'] = 1;
            $layout['margin_x'] = 0;
            $layout['margin_y'] = 0;
            $layout['page_width'] = $layout['width'];
            $layout['page_height'] = $layout['height'];
        }

        $layout['per_page'] = $layout['cols'] * $layout['rows'];
        $layout['qr'] = round(min($layout['height'] - 2 * $layout['pad'], $layout['width'] * 0.42), 2);

        return $layout;
    }

    /** Ukuran kertas untuk dompdf, dalam point. */
    public static function paper(array $layout): array
    {
        $pt = 72 / 25.4;

        return [0, 0, round($layout['page_width'] * $pt, 2), round($layout['page_height'] * $pt, 2)];
    }
}
