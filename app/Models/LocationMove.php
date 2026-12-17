<?php

namespace App\Models;

use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Putaway (dari "belum ditempatkan" ke rak) atau pindah barang antar lokasi
 * rak di satu gudang. Langsung berlaku saat disimpan; saldo gudang tidak
 * berubah, hanya letaknya. Lihat App\Locations\LocationLedger::relocate.
 */
class LocationMove extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use FiltersByDate, GeneratesDocumentCode;

    public const KIND_PUTAWAY = 'putaway';

    public const KIND_MOVE = 'move';

    public const KINDS = [
        self::KIND_PUTAWAY => 'Putaway',
        self::KIND_MOVE => 'Pindah lokasi',
    ];

    protected $fillable = ['code', 'date', 'warehouse_id', 'kind', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    protected static function codePrefix(): string
    {
        return 'LOK-'.now()->format('Ym').'-';
    }

    public function items(): HasMany
    {
        return $this->hasMany(LocationMoveItem::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Gudang dokumen ini (dipakai StockService/LocationLedger). */
    public function warehouseId(): int
    {
        return (int) $this->warehouse_id;
    }

    public function scopeInWarehouse(Builder $query, $warehouseId): Builder
    {
        return $query->when(filled($warehouseId) && (int) $warehouseId > 0, fn (Builder $q) => $q->where('warehouse_id', (int) $warehouseId));
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")
                ->orWhereLike('note', "%{$term}%")
                ->orWhereHas('items.product', fn (Builder $q) => $q->search($term));
        }));
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['kind_label' => $this->kindLabel()];
    }
}
