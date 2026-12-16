<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Penyesuaian saldo bahan baku: stok awal, hasil hitung ulang, bahan rusak
 * atau hilang, dan pemakaian di luar produksi. Langsung berlaku saat
 * disimpan, dan tidak bisa diubah sesudahnya (koreksi = dokumen baru).
 */
class MaterialAdjustment extends Model
{
    use \App\Models\Concerns\BelongsToWarehouse;
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    public const REASONS = [
        'opening' => 'Stok awal',
        'count' => 'Hasil hitung ulang (opname)',
        'damaged' => 'Rusak / tidak terpakai',
        'lost' => 'Hilang',
        'usage' => 'Pemakaian lain (sampel, uji coba)',
        'other' => 'Lainnya',
        'transfer' => 'Pindah gudang',
    ];

    public const REASON_TRANSFER = 'transfer';

    protected $fillable = ['code', 'date', 'reason', 'to_warehouse_id', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(MaterialAdjustmentItem::class);
    }

    /** Gudang tujuan, hanya untuk pindah gudang. */
    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function isTransfer(): bool
    {
        return $this->reason === self::REASON_TRANSFER;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['reason_label' => $this->reasonLabel()];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")->orWhereLike('note', "%{$term}%");
        }));
    }

    protected static function codePrefix(): string
    {
        return 'ADJB-'.now()->format('Ym').'-';
    }
}
