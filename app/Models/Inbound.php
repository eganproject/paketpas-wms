<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\HasApprovalWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Inbound extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use \App\Models\Concerns\BelongsToWarehouse;

    use FiltersByDate, GeneratesDocumentCode, HasApprovalWorkflow;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    protected $fillable = [
        'code',
        'date',
        'supplier_id',
        'reference',
        'note',
        'status',
        'posted_at',
        'user_id',
        'submitted_at',
        'submitted_by',
        'approved_at',
        'approved_by',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'posted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(InboundItem::class);
    }

    public function cartons(): HasMany
    {
        return $this->hasMany(Carton::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    /**
     * Nilai turunan yang dibaca tampilan Next.js (lihat ViewDataSerializer).
     *
     * Tidak pernah memuat relasi: jumlah unit hanya dihitung dari baris
     * yang sudah dimuat atau dari hasil withSum.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $total = match (true) {
            array_key_exists('items_sum_quantity', $this->attributes) => (int) $this->attributes['items_sum_quantity'],
            $this->relationLoaded('items') => $this->totalQuantity(),
            default => null,
        };

        return [
            'status_label' => $this->statusLabel(),
            'status_variant' => $this->statusVariant(),
            'is_editable' => $this->isEditable(),
            'is_draft' => $this->isDraft(),
            'is_pending' => $this->isPending(),
            'is_rejected' => $this->isRejected(),
            'is_posted' => $this->isPosted(),
            'total_quantity' => $total,
            'damaged_quantity' => $this->relationLoaded('items') ? (int) $this->items->sum('damaged_quantity') : null,
            'carton_quantity' => $this->relationLoaded('items') ? (int) $this->items->sum('carton_quantity') : null,
        ];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->whereLike('code', "%{$term}%")
                    ->orWhereLike('reference', "%{$term}%")
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->whereLike('name', "%{$term}%"));
            });
        });
    }

    /**
     * Nomor dokumen berikutnya, contoh: IN-202608-0007.
     */
    protected static function codePrefix(): string
    {
        return 'IN-'.now()->format('Ym').'-';
    }

    protected function postedLabel(): string
    {
        return 'Diposting';
    }
}
