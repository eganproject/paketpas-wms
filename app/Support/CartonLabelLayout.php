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

    /** @return array<string, mixed> */
    public static function get(?string $key): array
    {
        $all = self::all();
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
