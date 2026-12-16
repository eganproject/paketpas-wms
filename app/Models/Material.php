<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bahan baku (kain, benang, kancing, botol, cairan, dsb.).
 *
 * Terpisah dari Product: jumlahnya desimal dan bahan tidak pernah dijual
 * atau dikirim ke marketplace. Saldo hanya berubah lewat
 * App\Inventory\MaterialStock, yang juga menjaga harga rata-rata (cost).
 */
class Material extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    /** Satuan yang disarankan di form; satuan lain tetap boleh diketik. */
    public const UNITS = [
        'm' => 'meter (m)',
        'cm' => 'centimeter (cm)',
        'yard' => 'yard',
        'roll' => 'roll',
        'kg' => 'kilogram (kg)',
        'g' => 'gram (g)',
        'l' => 'liter (l)',
        'ml' => 'mililiter (ml)',
        'pcs' => 'pcs',
        'lusin' => 'lusin',
        'pak' => 'pak',
    ];

    protected $attributes = [
        'is_active' => true,
        'stock' => 0,
        'min_stock' => 0,
        'cost' => 0,
    ];

    protected $fillable = [
        'code',
        'name',
        'category',
        'unit',
        'min_stock',
        'note',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'stock' => 'float',
            'min_stock' => 'float',
            'cost' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(MaterialMovement::class)->latest('id');
    }

    public function stockValue(): float
    {
        return round($this->stock * $this->cost, 2);
    }

    public function isLow(): bool
    {
        return $this->min_stock > 0 && $this->stock <= $this->min_stock;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'total_cost' => $this->stockValue(),
            'is_low' => $this->isLow(),
        ];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->whereLike('name', "%{$term}%")
                    ->orWhereLike('code', "%{$term}%")
                    ->orWhereLike('category', "%{$term}%");
            });
        });
    }

    protected static function codePrefix(): string
    {
        return 'BHN-';
    }
}
