<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pesanan pembelian ke pemasok.
 *
 * Draft (boleh diubah) -> Dipesan -> Diterima Sebagian -> Diterima Penuh.
 * PO yang tidak akan dipenuhi lagi bisa Ditutup (sisa dianggap batal), dan
 * PO tanpa penerimaan bisa Dibatalkan.
 */
class PurchaseOrder extends Model
{
    use \App\Models\Concerns\BelongsToWarehouse;
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ORDERED = 'ordered';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ORDERED => 'Dipesan',
        self::STATUS_PARTIAL => 'Diterima Sebagian',
        self::STATUS_RECEIVED => 'Diterima Penuh',
        self::STATUS_CLOSED => 'Ditutup',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    protected $fillable = ['code', 'supplier_id', 'date', 'expected_date', 'reference', 'note', 'user_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'expected_date' => 'date',
            'total' => 'float',
            'ordered_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(PurchaseBill::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function canReceive(): bool
    {
        return in_array($this->status, [self::STATUS_ORDERED, self::STATUS_PARTIAL], true);
    }

    /** Masih boleh ditagih: ada barang diterima yang belum ditagih. */
    public function canBill(): bool
    {
        return in_array($this->status, [self::STATUS_PARTIAL, self::STATUS_RECEIVED, self::STATUS_CLOSED], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function recalculateTotal(): void
    {
        $this->forceFill([
            'total' => round($this->items()->get()->sum(fn (PurchaseOrderItem $item) => $item->quantity * $item->unit_price), 2),
        ])->save();
    }

    /** Status sesudah penerimaan, dihitung dari sisa tiap baris. */
    public function refreshReceiptStatus(): void
    {
        $items = $this->items()->get();
        $received = $items->sum('received_quantity');
        $complete = $items->every(fn (PurchaseOrderItem $item) => $item->remainingQuantity() <= 0.0005);

        $status = $complete ? self::STATUS_RECEIVED : ($received > 0 ? self::STATUS_PARTIAL : self::STATUS_ORDERED);

        if ($this->status !== self::STATUS_CLOSED) {
            $this->forceFill(['status' => $status])->save();
        }
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'status_label' => $this->statusLabel(),
            'can_receive' => $this->canReceive(),
            'can_bill' => $this->canBill(),
        ];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")
                ->orWhereLike('reference', "%{$term}%")
                ->orWhereHas('supplier', fn (Builder $query) => $query->whereLike('name', "%{$term}%"));
        }));
    }

    protected static function codePrefix(): string
    {
        return 'PO-'.now()->format('Ym').'-';
    }
}
