<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Perintah produksi: rencana -> WIP -> hasil masuk stok.
 */
class ProductionOrder extends Model
{
    use \App\Models\Concerns\BelongsToWarehouse;
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Rencana',
        self::STATUS_IN_PROGRESS => 'Sedang Diproduksi (WIP)',
        self::STATUS_COMPLETED => 'Selesai',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    protected $fillable = ['code', 'date', 'target_date', 'note', 'extra_cost', 'user_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'target_date' => 'date',
            'completed_date' => 'date',
            'extra_cost' => 'float',
            'material_cost' => 'float',
            'total_cost' => 'float',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(ProductionOrderOutput::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ProductionOrderMaterial::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isInProgress(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Nilai bahan yang sedang di produksi (WIP). Butuh materials dimuat. */
    public function wipValue(): float
    {
        if (! $this->isInProgress()) {
            return 0.0;
        }

        return round($this->materials->sum(fn (ProductionOrderMaterial $line) => $line->issued_cost - $line->returned_cost), 2);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'status_label' => $this->statusLabel(),
            'wip_value' => $this->relationLoaded('materials') ? $this->wipValue() : null,
            'is_late' => $this->target_date !== null && in_array($this->status, [self::STATUS_DRAFT, self::STATUS_IN_PROGRESS], true)
                && $this->target_date->lt(today()),
        ];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")
                ->orWhereLike('note', "%{$term}%")
                ->orWhereHas('outputs.product', fn (Builder $query) => $query->whereLike('name', "%{$term}%")->orWhereLike('sku', "%{$term}%"));
        }));
    }

    protected static function codePrefix(): string
    {
        return 'PRD-'.now()->format('Ym').'-';
    }
}
