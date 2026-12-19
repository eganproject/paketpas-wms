<?php

namespace App\Locations;

use App\Models\LocationStock;
use App\Models\Product;
use App\Models\WarehouseLocation;
use App\Support\Measure;
use Illuminate\Support\Collection;

/**
 * Kapasitas rak: batas CBM dan/atau kg per lokasi (modul Lokasi Rak).
 * Lihat docs/BERAT-DIMENSI.md.
 *
 * Isi rak dihitung dari saldo lokasi (bagus + karantina) × ukuran per pcs.
 * Barang tanpa ukuran per pcs memakai ukuran koli ÷ isi per koli; tanpa
 * keduanya, barang itu dihitung sebagai "belum lengkap" dan tidak menambah
 * isi, jadi persentasenya ditampilkan sebagai perkiraan bawah.
 */
class LocationCapacity
{
    /** Persen terisi yang dianggap hampir penuh. */
    public const NEARLY_FULL = 90;

    public function mode(): string
    {
        return (string) (module_setting('locations.capacity_mode') ?: 'warn');
    }

    /**
     * Isi saat ini per lokasi.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, array{cbm: float, weight_kg: float, incomplete: int}>
     */
    public function usage(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        $qty = '(location_stocks.stock + location_stocks.damaged_stock) * 1.0';
        $unitCbm = 'CASE WHEN products.length_cm IS NOT NULL AND products.width_cm IS NOT NULL AND products.height_cm IS NOT NULL '
            .'THEN products.length_cm * 1.0 * products.width_cm * products.height_cm '
            .'WHEN products.carton_length_cm IS NOT NULL AND products.carton_width_cm IS NOT NULL AND products.carton_height_cm IS NOT NULL AND products.units_per_carton > 0 '
            .'THEN products.carton_length_cm * 1.0 * products.carton_width_cm * products.carton_height_cm / products.units_per_carton END';
        $unitGrams = 'CASE WHEN products.weight_grams IS NOT NULL THEN products.weight_grams * 1.0 '
            .'WHEN products.carton_weight_grams IS NOT NULL AND products.units_per_carton > 0 THEN products.carton_weight_grams * 1.0 / products.units_per_carton END';

        return LocationStock::query()
            ->join('products', 'products.id', '=', 'location_stocks.product_id')
            ->whereIn('location_stocks.location_id', $locationIds)
            ->toBase()
            ->groupBy('location_stocks.location_id')
            ->selectRaw("location_stocks.location_id as location_id, "
                ."SUM({$qty} * COALESCE({$unitCbm}, 0)) / 1000000.0 as cbm, "
                ."SUM({$qty} * COALESCE({$unitGrams}, 0)) / 1000.0 as weight_kg, "
                ."SUM(CASE WHEN (location_stocks.stock + location_stocks.damaged_stock) > 0 AND (({$unitCbm}) IS NULL OR ({$unitGrams}) IS NULL) THEN 1 ELSE 0 END) as incomplete")
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->location_id => [
                'cbm' => round((float) $row->cbm, 6),
                'weight_kg' => round((float) $row->weight_kg, 3),
                'incomplete' => (int) $row->incomplete,
            ]])
            ->all();
    }

    /**
     * Ringkasan kapasitas untuk layar. Null bila lokasi tanpa batas.
     *
     * @param  array{cbm: float, weight_kg: float, incomplete: int}|null  $usage
     * @return array{max_cbm: ?float, max_weight_kg: ?float, cbm: float, weight_kg: float, percent: ?int, incomplete: int, state: string}
     */
    public static function describe(WarehouseLocation $location, ?array $usage): array
    {
        $usage ??= ['cbm' => 0.0, 'weight_kg' => 0.0, 'incomplete' => 0];
        $percent = self::percent($location, $usage['cbm'], $usage['weight_kg']);

        return [
            'max_cbm' => $location->max_cbm ?: null,
            'max_weight_kg' => $location->max_weight_kg ?: null,
            'cbm' => $usage['cbm'],
            'weight_kg' => $usage['weight_kg'],
            'percent' => $percent,
            'incomplete' => $usage['incomplete'],
            'state' => match (true) {
                $percent === null => 'unlimited',
                $percent > 100 => 'over',
                $percent >= self::NEARLY_FULL => 'nearly_full',
                default => 'ok',
            },
        ];
    }

    /** Persen terisi (yang paling penuh antara volume dan berat), null bila tanpa batas. */
    public static function percent(WarehouseLocation $location, float $cbm, float $weightKg): ?int
    {
        $ratios = array_filter([
            $location->max_cbm > 0 ? $cbm / $location->max_cbm : null,
            $location->max_weight_kg > 0 ? $weightKg / $location->max_weight_kg : null,
        ], fn ($ratio) => $ratio !== null);

        return $ratios === [] ? null : (int) round(max($ratios) * 100);
    }

    /**
     * Apakah tambahan barang muat di lokasi. Barang tanpa ukuran selalu
     * dianggap muat (tidak ditebak).
     *
     * @param  array{cbm: float, weight_kg: float, incomplete: int}|null  $usage  isi saat ini (null = dihitung)
     */
    public function fits(WarehouseLocation $location, Product $product, int $quantity, ?array $usage = null): bool
    {
        if (! ($location->max_cbm > 0) && ! ($location->max_weight_kg > 0)) {
            return true;
        }

        $usage ??= $this->usage([$location->id])[$location->id] ?? ['cbm' => 0.0, 'weight_kg' => 0.0, 'incomplete' => 0];
        $add = self::perUnit($product);

        if ($location->max_cbm > 0 && $add['cbm'] !== null && $usage['cbm'] + $add['cbm'] * $quantity > $location->max_cbm + 1e-9) {
            return false;
        }

        return ! ($location->max_weight_kg > 0 && $add['weight_kg'] !== null
            && $usage['weight_kg'] + $add['weight_kg'] * $quantity > $location->max_weight_kg + 1e-9);
    }

    /**
     * Rak lain yang masih muat untuk putaway: rak simpan/ambil aktif di gudang
     * yang sama, zona yang sama didahulukan, lalu urutan jalur. Hanya rak yang
     * punya batas kapasitas atau masih kosong yang dipertimbangkan, supaya
     * saran tidak mengarah ke rak yang isinya tak terukur.
     */
    public function alternative(int $warehouseId, Product $product, int $quantity, ?WarehouseLocation $instead = null): ?WarehouseLocation
    {
        $candidates = WarehouseLocation::query()->active()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('type', [WarehouseLocation::TYPE_STORAGE, WarehouseLocation::TYPE_PICKING])
            ->when($instead, fn ($q) => $q->whereKeyNot($instead->id))
            ->ordered()
            ->limit(500)
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $usage = $this->usage($candidates->pluck('id')->all());
        $zone = $instead?->zone;

        return $candidates
            ->sortBy(fn (WarehouseLocation $l) => $zone !== null && $l->zone === $zone ? 0 : 1, SORT_REGULAR)
            ->first(function (WarehouseLocation $location) use ($usage, $product, $quantity) {
                $current = $usage[$location->id] ?? null;
                $limited = $location->max_cbm > 0 || $location->max_weight_kg > 0;

                if (! $limited) {
                    return $current === null;
                }

                return $this->fits($location, $product, $quantity, $current ?? ['cbm' => 0.0, 'weight_kg' => 0.0, 'incomplete' => 0]);
            });
    }

    /**
     * Baris pindah yang melebihi kapasitas rak tujuan.
     *
     * @param  iterable<array{product_id: int, to_location_id: ?int, from_location_id?: ?int, quantity: int}>  $lines
     * @return list<array{index: int, code: string, percent: int}>
     */
    public function overflows(iterable $lines): array
    {
        $lines = collect($lines)->values();
        $targetIds = $lines->pluck('to_location_id')->filter()->unique()->values()->all();
        $locations = WarehouseLocation::query()->whereKey($targetIds)->get()
            ->filter(fn (WarehouseLocation $l) => $l->max_cbm > 0 || $l->max_weight_kg > 0)
            ->keyBy('id');

        if ($locations->isEmpty()) {
            return [];
        }

        $usage = $this->usage($locations->keys()->all());
        $products = Product::query()->whereKey($lines->pluck('product_id')->unique()->all())->get()->keyBy('id');
        $result = [];

        foreach ($lines as $index => $line) {
            $location = $locations->get((int) ($line['to_location_id'] ?? 0));
            $product = $products->get((int) $line['product_id']);

            if (! $location || ! $product) {
                continue;
            }

            $current = $usage[$location->id] ?? ['cbm' => 0.0, 'weight_kg' => 0.0, 'incomplete' => 0];
            $add = self::perUnit($product);
            // Baris-baris berikutnya ke rak yang sama menumpuk.
            $usage[$location->id] = [
                'cbm' => $current['cbm'] + (float) $add['cbm'] * (int) $line['quantity'],
                'weight_kg' => $current['weight_kg'] + (float) $add['weight_kg'] * (int) $line['quantity'],
                'incomplete' => $current['incomplete'],
            ];
            $percent = self::percent($location, $usage[$location->id]['cbm'], $usage[$location->id]['weight_kg']);

            if ($percent !== null && $percent > 100) {
                $result[] = ['index' => $index, 'code' => $location->code, 'percent' => $percent];
            }
        }

        return $result;
    }

    /**
     * Ukuran per pcs untuk isi rak: ukuran satuan, atau koli ÷ isi per koli.
     *
     * @return array{cbm: ?float, weight_kg: ?float}
     */
    public static function perUnit(Product $product): array
    {
        $unit = Measure::unit($product);
        $per = (int) $product->units_per_carton;

        if ($unit['cbm'] === null && $per > 0) {
            $carton = Measure::cbm($product->carton_length_cm, $product->carton_width_cm, $product->carton_height_cm);
            $unit['cbm'] = $carton === null ? null : $carton / $per;
        }

        if ($unit['weight_kg'] === null && $per > 0 && $product->carton_weight_grams) {
            $unit['weight_kg'] = $product->carton_weight_grams / 1000 / $per;
        }

        return $unit;
    }
}
