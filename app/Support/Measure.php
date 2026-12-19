<?php

namespace App\Support;

use App\Models\Product;

/**
 * Berat, volume (CBM), dan berat volumetrik. Lihat docs/BERAT-DIMENSI.md.
 *
 * Satuan simpan: berat dalam gram, ukuran dalam cm (bilangan bulat, sama
 * dengan yang diminta Shopee/TikTok). Satuan tampil: kg dan m³ (CBM).
 *
 * Hitungan per baris dokumen:
 *  - Barang dengan isi per koli dan ukuran koli: koli utuh memakai berat &
 *    ukuran koli, sisanya (pcs lepas) memakai ukuran per pcs.
 *  - Koli tanpa ukuran sendiri diperkirakan dari isi × ukuran per pcs.
 *  - Paket bundling: jumlah dari barang isinya.
 *  - Data yang kosong tidak ditebak: baris dihitung sebagai "belum lengkap"
 *    supaya totalnya tidak tampak pasti padahal kurang.
 */
final class Measure
{
    public const DEFAULT_DIVISOR = 6000;

    /** Pembagi berat volumetrik (P×L×T cm ÷ pembagi = kg). */
    public static function divisor(): int
    {
        $value = (int) (function_exists('module_setting') ? module_setting('products.volumetric_divisor') : 0);

        return $value > 0 ? $value : self::DEFAULT_DIVISOR;
    }

    /** Volume dalam m³ (CBM), null bila salah satu sisi kosong. */
    public static function cbm(?int $length, ?int $width, ?int $height): ?float
    {
        if (! $length || ! $width || ! $height) {
            return null;
        }

        return $length * $width * $height / 1_000_000;
    }

    /** Berat volumetrik dalam kg. */
    public static function volumetricKg(?float $cbm, ?int $divisor = null): ?float
    {
        return $cbm === null ? null : $cbm * 1_000_000 / ($divisor ?: self::divisor());
    }

    /**
     * Berat & volume satu satuan dasar.
     *
     * @return array{weight_kg: ?float, cbm: ?float}
     */
    public static function unit(Product $product): array
    {
        if ($product->isBundle()) {
            $components = $product->relationLoaded('bundleComponents')
                ? $product->bundleComponents
                : $product->bundleComponents()->with('component')->get();

            if ($components->isEmpty()) {
                return ['weight_kg' => self::grams($product->weight_grams), 'cbm' => self::ownCbm($product)];
            }

            $weight = 0.0;
            $cbm = 0.0;

            foreach ($components as $line) {
                $part = $line->component ? self::unit($line->component) : ['weight_kg' => null, 'cbm' => null];
                $weight = $weight === null || $part['weight_kg'] === null ? null : $weight + $part['weight_kg'] * $line->quantity;
                $cbm = $cbm === null || $part['cbm'] === null ? null : $cbm + $part['cbm'] * $line->quantity;
            }

            // Berat/ukuran paket yang diisi sendiri (mis. sudah dikemas) menang.
            return [
                'weight_kg' => self::grams($product->weight_grams) ?? $weight,
                'cbm' => self::ownCbm($product) ?? $cbm,
            ];
        }

        return ['weight_kg' => self::grams($product->weight_grams), 'cbm' => self::ownCbm($product)];
    }

    /**
     * Berat & volume satu koli. `estimated` menyala bila salah satunya
     * diperkirakan dari isi × ukuran per pcs.
     *
     * @return array{weight_kg: ?float, cbm: ?float, estimated: bool}
     */
    public static function carton(Product $product, ?int $perCarton = null): array
    {
        $per = (int) ($perCarton ?: $product->units_per_carton);
        $unit = self::unit($product);
        $weight = self::grams($product->carton_weight_grams);
        $cbm = self::cbm($product->carton_length_cm, $product->carton_width_cm, $product->carton_height_cm);
        $estimated = false;

        if ($weight === null && $per > 0 && $unit['weight_kg'] !== null) {
            $weight = $unit['weight_kg'] * $per;
            $estimated = true;
        }

        if ($cbm === null && $per > 0 && $unit['cbm'] !== null) {
            $cbm = $unit['cbm'] * $per;
            $estimated = true;
        }

        return ['weight_kg' => $weight, 'cbm' => $cbm, 'estimated' => $estimated];
    }

    /**
     * Berat & volume satu baris dokumen.
     *
     * @param  int|null  $cartons  jumlah koli utuh bila diketahui (Barang Masuk)
     * @param  bool  $packCartons  pecah jumlah pcs menjadi koli utuh + sisa
     *                             (PO, Pindah Stok); pesanan tidak.
     * @param  int|null  $perCarton  isi per koli di baris dokumen (Barang Masuk
     *                             menyimpan salinannya sendiri)
     * @return array{weight_kg: ?float, cbm: ?float}
     */
    public static function line(Product $product, int $quantity, ?int $cartons = null, bool $packCartons = true, ?int $perCarton = null): array
    {
        if ($quantity <= 0) {
            return ['weight_kg' => 0.0, 'cbm' => 0.0];
        }

        $per = (int) ($perCarton ?: $product->units_per_carton);

        if ($cartons === null) {
            $cartons = $packCartons && $per > 0 && ! $product->isBundle() ? intdiv($quantity, $per) : 0;
        }

        $cartons = $per > 0 ? max(0, min($cartons, intdiv($quantity, $per))) : 0;
        $loose = $quantity - $cartons * $per;
        $unit = self::unit($product);
        $carton = $cartons > 0 ? self::carton($product, $per) : ['weight_kg' => 0.0, 'cbm' => 0.0];

        $sum = function (?float $cartonValue, ?float $unitValue) use ($cartons, $loose): ?float {
            if (($cartons > 0 && $cartonValue === null) || ($loose > 0 && $unitValue === null)) {
                return null;
            }

            return ($cartons > 0 ? $cartonValue * $cartons : 0) + ($loose > 0 ? $unitValue * $loose : 0);
        };

        return [
            'weight_kg' => $sum($carton['weight_kg'], $unit['weight_kg']),
            'cbm' => $sum($carton['cbm'], $unit['cbm']),
        ];
    }

    /**
     * Total beberapa baris, siap dikirim ke layar.
     *
     * @param  iterable<array{0: Product|null, 1: int, 2?: int|null, 3?: int|null}>  $lines  [barang, jumlah, koli?, isi per koli?]
     * @return array{weight_kg: float, cbm: float, volumetric_kg: float, chargeable_kg: float, lines: int, incomplete: int, divisor: int}
     */
    public static function total(iterable $lines, bool $packCartons = true): array
    {
        $weight = 0.0;
        $cbm = 0.0;
        $count = 0;
        $incomplete = 0;

        foreach ($lines as $line) {
            [$product, $quantity] = $line;
            $count++;

            if (! $product) {
                $incomplete++;

                continue;
            }

            $part = self::line($product, (int) $quantity, $line[2] ?? null, $packCartons, $line[3] ?? null);

            if ($part['weight_kg'] === null || $part['cbm'] === null) {
                $incomplete++;
            }

            $weight += (float) $part['weight_kg'];
            $cbm += (float) $part['cbm'];
        }

        $divisor = self::divisor();
        $volumetric = self::volumetricKg($cbm, $divisor);

        return [
            'weight_kg' => round($weight, 3),
            'cbm' => round($cbm, 6),
            'volumetric_kg' => round($volumetric, 3),
            'chargeable_kg' => round(max($weight, $volumetric), 3),
            'lines' => $count,
            'incomplete' => $incomplete,
            'divisor' => $divisor,
        ];
    }

    /**
     * Total dari id barang: barangnya dimuat sekali (beserta isi paket),
     * jadi tidak bergantung pada kolom yang dimuat tampilan.
     *
     * @param  iterable<array{0: int|null, 1: int|float, 2?: int|null, 3?: int|null}>  $lines  [id barang, jumlah, koli?, isi per koli?]
     * @return array{weight_kg: float, cbm: float, volumetric_kg: float, chargeable_kg: float, lines: int, incomplete: int, divisor: int}
     */
    public static function totalForIds(iterable $lines, bool $packCartons = true): array
    {
        $lines = collect($lines)->values();
        $products = self::products($lines->pluck(0)->filter()->unique()->all());

        return self::total($lines->map(fn (array $line) => [
            $line[0] ? $products->get($line[0]) : null,
            (int) round((float) $line[1]),
            $line[2] ?? null,
            $line[3] ?? null,
        ]), $packCartons);
    }

    /**
     * @param  array<int, int>  $ids
     * @return \Illuminate\Support\Collection<int, Product>
     */
    public static function products(array $ids): \Illuminate\Support\Collection
    {
        if ($ids === []) {
            return collect();
        }

        return Product::query()
            ->whereIn('id', $ids)
            ->with('bundleComponents.component')
            ->get()
            ->keyBy('id');
    }

    private static function grams(?int $grams): ?float
    {
        return $grams ? $grams / 1000 : null;
    }

    private static function ownCbm(Product $product): ?float
    {
        return self::cbm($product->length_cm, $product->width_cm, $product->height_cm);
    }
}
