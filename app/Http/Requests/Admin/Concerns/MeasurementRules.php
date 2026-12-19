<?php

namespace App\Http\Requests\Admin\Concerns;

/**
 * Berat & ukuran barang per satuan dasar dan per koli (docs/BERAT-DIMENSI.md).
 *
 * Kolom yang tidak dikirim tidak diubah; dikirim kosong/0 berarti dihapus.
 */
final class MeasurementRules
{
    /** @var list<string> */
    public const FIELDS = [
        'weight_grams', 'length_cm', 'width_cm', 'height_cm',
        'carton_weight_grams', 'carton_length_cm', 'carton_width_cm', 'carton_height_cm',
    ];

    /** @return array<string, mixed> */
    public static function rules(string $prefix = ''): array
    {
        $rules = [];

        foreach (self::FIELDS as $field) {
            $rules[$prefix.$field] = str_contains($field, 'weight')
                // Maks. 1 ton per pcs / per koli.
                ? ['nullable', 'integer', 'min:1', 'max:1000000']
                // Kolom smallint: maks. 6,5 m per sisi.
                : ['nullable', 'integer', 'min:1', 'max:65000'];
        }

        return $rules;
    }

    /**
     * Normalkan isian: kosong/0 menjadi null, desimal dibulatkan.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        $out = [];

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $raw = is_string($input[$field]) ? str_replace(',', '.', trim($input[$field])) : $input[$field];
            $out[$field] = is_numeric($raw) && (float) $raw > 0 ? (int) round((float) $raw) : null;
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function attributes(string $prefix = ''): array
    {
        return [
            $prefix.'weight_grams' => 'berat',
            $prefix.'length_cm' => 'panjang',
            $prefix.'width_cm' => 'lebar',
            $prefix.'height_cm' => 'tinggi',
            $prefix.'carton_weight_grams' => 'berat koli',
            $prefix.'carton_length_cm' => 'panjang koli',
            $prefix.'carton_width_cm' => 'lebar koli',
            $prefix.'carton_height_cm' => 'tinggi koli',
        ];
    }
}
