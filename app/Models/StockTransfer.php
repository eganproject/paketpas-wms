<?php

namespace App\Models;

use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pindah stok layak jual dari satu gudang ke gudang lain.
 *
 * Draf bisa diubah; begitu diproses, unitnya keluar dari gudang asal dan
 * masuk ke gudang tujuan dalam satu transaksi (StockService::postTransfer).
 */
class StockTransfer extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use FiltersByDate, GeneratesDocumentCode;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    protected $fillable = ['code', 'date', 'from_warehouse_id', 'to_warehouse_id', 'note', 'status', 'user_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'posted_at' => 'datetime',
        ];
    }

    protected static function codePrefix(): string
    {
        return 'TRF-'.now()->format('Ym').'-';
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    /** Koli yang discan ikut pindah (lihat StockTransferCarton). */
    public function cartonLinks(): HasMany
    {
        return $this->hasMany(StockTransferCarton::class);
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function isEditable(): bool
    {
        return $this->isDraft();
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(fn (Builder $q) => $q
            ->whereLike('code', "%{$term}%")
            ->orWhereLike('note', "%{$term}%")
            ->orWhereHas('items.product', fn (Builder $p) => $p
                ->whereLike('name', "%{$term}%")
                ->orWhereLike('sku', "%{$term}%"))));
    }

    public function scopeTouchingWarehouse(Builder $query, $warehouseId): Builder
    {
        return $query->when(filled($warehouseId) && (int) $warehouseId > 0, fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q
                ->where('from_warehouse_id', (int) $warehouseId)
                ->orWhere('to_warehouse_id', (int) $warehouseId)));
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'status_label' => $this->isPosted() ? 'Diproses' : 'Draf',
            'is_editable' => $this->isEditable(),
        ];
    }
}
