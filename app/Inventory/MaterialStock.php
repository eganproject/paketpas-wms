<?php

namespace App\Inventory;

use App\Models\Material;
use App\Models\MaterialMovement;
use App\Models\MaterialWarehouseStock;
use App\Models\Warehouse;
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
 * - Saldo dicatat per gudang (material_stocks) dan totalnya di
 *   materials.stock. Gudang diambil dari dokumen (warehouseId()) kecuali
 *   pemanggil menyebut gudang lain. Harga rata-rata satu untuk semua gudang.
 *
 * Harus dipanggil di dalam transaksi; baris bahan dikunci supaya dua
 * dokumen tidak menghitung dari saldo yang sama.
 */
class MaterialStock
{
    /** Jumlah desimal yang dianggap nol (selisih pembulatan 3 angka). */
    public const EPSILON = 0.0005;

    public function in(int $materialId, float $quantity, ?float $unitCost, Model $reference, string $description, ?string $date = null, ?int $warehouseId = null): MaterialMovement
    {
        return $this->move($materialId, 'in', $quantity, $unitCost, $reference, $description, $date, $warehouseId);
    }

    public function out(int $materialId, float $quantity, Model $reference, string $description, ?string $date = null, ?int $warehouseId = null): MaterialMovement
    {
        return $this->move($materialId, 'out', $quantity, null, $reference, $description, $date, $warehouseId);
    }

    /** Gudang dokumen; default bila dokumen tidak punya gudang. */
    public static function warehouseOf(Model $reference): int
    {
        return method_exists($reference, 'warehouseId') ? $reference->warehouseId() : Warehouse::defaultId();
    }

    /**
     * Pastikan semua bahan cukup sebelum transaksi, supaya pesan galat
     * menyebut semua yang kurang sekaligus.
     *
     * @param  array<int, float>  $needs  material_id => jumlah
     */
    public function assertAvailable(array $needs, string $errorKey = 'items', ?int $warehouseId = null): void
    {
        $warehouseId ??= Warehouse::defaultId();
        $materials = Material::query()->whereIn('id', array_keys($needs))->get()->keyBy('id');
        $levels = MaterialWarehouseStock::breakdown(array_keys($needs));
        $where = Warehouse::isMulti() ? ' di '.(Warehouse::query()->find($warehouseId)?->name ?? 'gudang ini') : '';
        $errors = [];

        foreach ($needs as $id => $quantity) {
            $material = $materials->get($id);
            $available = (float) ($levels[$id][$warehouseId] ?? 0);

            if ($material && $quantity - $available > self::EPSILON) {
                $errors[] = sprintf(
                    'Stok %s%s tidak cukup: butuh %s, tersedia %s %s.',
                    $material->name, $where, self::format($quantity), self::format($available), $material->unit,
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

    protected function move(int $materialId, string $type, float $quantity, ?float $unitCost, Model $reference, string $description, ?string $date, ?int $warehouseId): MaterialMovement
    {
        $warehouseId ??= self::warehouseOf($reference);
        $quantity = self::round($quantity);

        if ($quantity <= 0) {
            throw ValidationException::withMessages(['items' => 'Jumlah bahan harus lebih dari nol.']);
        }

        return DB::transaction(function () use ($materialId, $type, $quantity, $unitCost, $reference, $description, $date, $warehouseId) {
            $material = Material::query()->lockForUpdate()->findOrFail($materialId);
            $current = (float) $material->stock;
            $cost = (float) $material->cost;
            $row = $this->lockedWarehouseRow($material, $warehouseId);
            $warehouseCurrent = (float) $row->stock;

            if ($type === 'in') {
                $unitCost = $unitCost ?? $cost;
                $balance = self::round($current + $quantity);
                $warehouseBalance = self::round($warehouseCurrent + $quantity);
                // Saldo negatif tidak mungkin, tetapi saldo nol (atau sisa
                // pembulatan) berarti rata-rata lama tidak berbobot lagi.
                $newCost = $current > self::EPSILON
                    ? (($current * $cost) + ($quantity * $unitCost)) / $balance
                    : $unitCost;
            } else {
                $balance = self::round($current - $quantity);
                $warehouseBalance = self::round($warehouseCurrent - $quantity);

                if ($balance < -self::EPSILON || $warehouseBalance < -self::EPSILON) {
                    $where = Warehouse::isMulti() ? ' di '.(Warehouse::query()->find($warehouseId)?->name ?? 'gudang ini') : '';

                    throw ValidationException::withMessages([
                        'items' => sprintf('Stok %s%s tidak cukup (tersisa %s %s).', $material->name, $where, self::format(min($current, $warehouseCurrent)), $material->unit),
                    ]);
                }

                $balance = max(0, $balance);
                $warehouseBalance = max(0, $warehouseBalance);
                $unitCost = $cost;
                $newCost = $cost;
            }

            $row->forceFill(['stock' => $warehouseBalance])->save();
            $material->forceFill(['stock' => $balance, 'cost' => round($newCost, 4)])->save();

            return MaterialMovement::create([
                'material_id' => $material->id,
                'warehouse_id' => $warehouseId,
                'warehouse_balance_after' => $warehouseBalance,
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

    /**
     * Baris saldo gudang, dikunci. Selisih total vs jumlah gudang dibukukan
     * ke gudang default lebih dulu, supaya jumlah gudang selalu = total.
     */
    protected function lockedWarehouseRow(Material $material, int $warehouseId): MaterialWarehouseStock
    {
        $rows = MaterialWarehouseStock::query()->lockForUpdate()->where('material_id', $material->id)->get()->keyBy('warehouse_id');
        $drift = self::round((float) $material->stock - (float) $rows->sum('stock'));

        if (abs($drift) > self::EPSILON) {
            $defaultId = Warehouse::defaultId();
            $default = $rows->get($defaultId) ?? new MaterialWarehouseStock(['warehouse_id' => $defaultId, 'material_id' => $material->id, 'stock' => 0]);
            $default->forceFill(['stock' => self::round((float) $default->stock + $drift)])->save();
            $rows->put($defaultId, $default);
        }

        return $rows->get($warehouseId) ?? new MaterialWarehouseStock(['warehouse_id' => $warehouseId, 'material_id' => $material->id, 'stock' => 0]);
    }
}
