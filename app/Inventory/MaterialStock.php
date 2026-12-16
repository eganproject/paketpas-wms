<?php

namespace App\Inventory;

use App\Models\Material;
use App\Models\MaterialMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pintu perubahan saldo bahan baku.
 *
 * - Bahan masuk dengan harga: harga rata-rata bergerak diperbarui,
 *   (saldo x rata-rata + masuk x harga) / (saldo + masuk).
 * - Bahan masuk tanpa harga (mis. sisa produksi yang dikembalikan) memakai
 *   harga yang diberikan pemanggil; null = harga rata-rata sekarang.
 * - Bahan keluar selalu dinilai dengan harga rata-rata saat itu, dan saldo
 *   tidak boleh negatif.
 *
 * Harus dipanggil di dalam transaksi; baris bahan dikunci supaya dua
 * dokumen tidak menghitung dari saldo yang sama.
 */
class MaterialStock
{
    /** Jumlah desimal yang dianggap nol (selisih pembulatan 3 angka). */
    public const EPSILON = 0.0005;

    public function in(int $materialId, float $quantity, ?float $unitCost, Model $reference, string $description, ?string $date = null): MaterialMovement
    {
        return $this->move($materialId, 'in', $quantity, $unitCost, $reference, $description, $date);
    }

    public function out(int $materialId, float $quantity, Model $reference, string $description, ?string $date = null): MaterialMovement
    {
        return $this->move($materialId, 'out', $quantity, null, $reference, $description, $date);
    }

    /**
     * Pastikan semua bahan cukup sebelum transaksi, supaya pesan galat
     * menyebut semua yang kurang sekaligus.
     *
     * @param  array<int, float>  $needs  material_id => jumlah
     */
    public function assertAvailable(array $needs, string $errorKey = 'items'): void
    {
        $materials = Material::query()->whereIn('id', array_keys($needs))->get()->keyBy('id');
        $errors = [];

        foreach ($needs as $id => $quantity) {
            $material = $materials->get($id);

            if ($material && $quantity - $material->stock > self::EPSILON) {
                $errors[] = sprintf(
                    'Stok %s tidak cukup: butuh %s, tersedia %s %s.',
                    $material->name, self::format($quantity), self::format($material->stock), $material->unit,
                );
            }
        }

        if ($errors) {
            throw ValidationException::withMessages([$errorKey => $errors]);
        }
    }

    public static function round(float $quantity): float
    {
        return round($quantity, 3);
    }

    public static function format(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, ',', '.'), '0'), ',');
    }

    protected function move(int $materialId, string $type, float $quantity, ?float $unitCost, Model $reference, string $description, ?string $date): MaterialMovement
    {
        $quantity = self::round($quantity);

        if ($quantity <= 0) {
            throw ValidationException::withMessages(['items' => 'Jumlah bahan harus lebih dari nol.']);
        }

        return DB::transaction(function () use ($materialId, $type, $quantity, $unitCost, $reference, $description, $date) {
            $material = Material::query()->lockForUpdate()->findOrFail($materialId);
            $current = (float) $material->stock;
            $cost = (float) $material->cost;

            if ($type === 'in') {
                $unitCost = $unitCost ?? $cost;
                $balance = self::round($current + $quantity);
                // Saldo negatif tidak mungkin, tetapi saldo nol (atau sisa
                // pembulatan) berarti rata-rata lama tidak berbobot lagi.
                $newCost = $current > self::EPSILON
                    ? (($current * $cost) + ($quantity * $unitCost)) / $balance
                    : $unitCost;
            } else {
                $balance = self::round($current - $quantity);

                if ($balance < -self::EPSILON) {
                    throw ValidationException::withMessages([
                        'items' => sprintf('Stok %s tidak cukup (tersisa %s %s).', $material->name, self::format($current), $material->unit),
                    ]);
                }

                $balance = max(0, $balance);
                $unitCost = $cost;
                $newCost = $cost;
            }

            $material->forceFill(['stock' => $balance, 'cost' => round($newCost, 4)])->save();

            return MaterialMovement::create([
                'material_id' => $material->id,
                'date' => $date ?? now()->toDateString(),
                'type' => $type,
                'quantity' => $quantity,
                'balance_after' => $balance,
                'unit_cost' => round($unitCost, 4),
                'total_cost' => round($quantity * $unitCost, 2),
                'cost_after' => round($newCost, 4),
                'reference_type' => $reference->getMorphClass(),
                'reference_id' => $reference->getKey(),
                'description' => $description,
                'user_id' => auth()->id(),
            ]);
        });
    }
}
