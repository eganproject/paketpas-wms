<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resep produksi satu barang jadi: bahan untuk output_quantity unit hasil.
 */
class Bom extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['product_id', 'output_quantity', 'extra_cost', 'note'];

    protected function casts(): array
    {
        return [
            'output_quantity' => 'integer',
            'extra_cost' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BomItem::class);
    }

    /**
     * Bahan untuk $quantity unit hasil. Butuh items sudah dimuat.
     *
     * @return array<int, float> material_id => jumlah
     */
    public function materialsFor(int $quantity): array
    {
        $per = max(1, $this->output_quantity);

        return $this->items->mapWithKeys(fn (BomItem $item) => [
            $item->material_id => round($item->quantity * $quantity / $per, 3),
        ])->all();
    }

    /**
     * Biaya standar per unit hasil dari harga rata-rata bahan sekarang + biaya
     * tambahan. Butuh items.material sudah dimuat.
     */
    public function standardUnitCost(): float
    {
        $per = max(1, $this->output_quantity);
        $materials = $this->items->sum(fn (BomItem $item) => $item->quantity * (float) ($item->material?->cost ?? 0));

        return round($materials / $per + $this->extra_cost, 4);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        $loaded = $this->relationLoaded('items') && $this->items->every(fn ($item) => $item->relationLoaded('material'));

        return ['standard_cost' => $loaded ? $this->standardUnitCost() : null];
    }
}
