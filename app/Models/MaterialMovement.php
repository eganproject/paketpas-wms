<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu baris kartu stok bahan baku: jumlah, saldo, dan nilai sesudahnya.
 */
class MaterialMovement extends Model
{
    use \App\Tenancy\BelongsToTenant;

    /**
     * Dokumen asal mutasi bahan. Kunci ini dipakai filter di URL.
     *
     * @var array<string, array{model: class-string, label: string, path: string}>
     */
    public const SOURCES = [
        'adjustment' => ['model' => MaterialAdjustment::class, 'label' => 'Penyesuaian Bahan', 'path' => '/admin/material-adjustments/'],
    ];

    protected $fillable = [
        'material_id',
        'date',
        'type',
        'quantity',
        'balance_after',
        'unit_cost',
        'total_cost',
        'cost_after',
        'reference_type',
        'reference_id',
        'description',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'quantity' => 'float',
            'balance_after' => 'float',
            'unit_cost' => 'float',
            'total_cost' => 'float',
            'cost_after' => 'float',
        ];
    }

    /** Daftarkan sumber mutasi dari modul lain (Pembelian, Produksi). */
    public static function sources(): array
    {
        return self::SOURCES + [
            'purchase' => ['model' => PurchaseReceipt::class, 'label' => 'Penerimaan Pembelian', 'path' => '/admin/purchase-receipts/'],
            'production' => ['model' => ProductionOrder::class, 'label' => 'Produksi', 'path' => '/admin/production-orders/'],
        ];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceKey(): ?string
    {
        foreach (self::sources() as $key => $source) {
            if ((new $source['model'])->getMorphClass() === $this->reference_type) {
                return $key;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        $key = $this->sourceKey();
        $source = $key ? self::sources()[$key] : null;

        return [
            'source_label' => $source['label'] ?? null,
            'source_url' => $source && $this->reference_id ? $source['path'].$this->reference_id : null,
            'signed_quantity' => $this->type === 'out' ? -$this->quantity : $this->quantity,
        ];
    }
}
