<?php

namespace App\Models;

use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu gelombang picking: banyak pesanan diambil dari rak sekali jalan, lalu
 * disortir ke slot per pesanan sebelum QC Kemas. Lihat docs/PICKING-GELOMBANG.md
 * dan App\Picking\BatchPicker.
 */
class PickBatch extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use FiltersByDate, GeneratesDocumentCode;

    public const STATUS_PICKING = 'picking';

    public const STATUS_SORTING = 'sorting';

    public const STATUS_DONE = 'done';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PICKING => 'Sedang diambil',
        self::STATUS_SORTING => 'Sedang disortir',
        self::STATUS_DONE => 'Selesai',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    /** Gelombang yang masih memegang pesanannya. */
    public const ACTIVE = [self::STATUS_PICKING, self::STATUS_SORTING];

    protected $fillable = ['code', 'warehouse_id', 'status', 'note', 'user_id'];

    protected function casts(): array
    {
        return [
            'picked_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected function dateFilterColumn(): string
    {
        return 'created_at';
    }

    protected static function codePrefix(): string
    {
        return 'PG-'.now()->format('Ym').'-';
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PickBatchOrder::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PickBatchLine::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PickBatchItem::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function picker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'picker_id');
    }

    public function sorter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sorter_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function isPicking(): bool
    {
        return $this->status === self::STATUS_PICKING;
    }

    public function isSorting(): bool
    {
        return $this->status === self::STATUS_SORTING;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('pick_batches.status', self::ACTIVE);
    }

    public function scopeInWarehouse(Builder $query, $warehouseId): Builder
    {
        return $query->when(filled($warehouseId) && (int) $warehouseId > 0, fn (Builder $q) => $q->where('pick_batches.warehouse_id', (int) $warehouseId));
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('pick_batches.code', "%{$term}%")
                ->orWhereLike('pick_batches.note', "%{$term}%")
                ->orWhereHas('orders.shipmentOrder', fn (Builder $q) => $q
                    ->whereLike('tracking_number', "%{$term}%")
                    ->orWhereLike('order_number', "%{$term}%"));
        }));
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['status_label' => $this->statusLabel()];
    }
}
