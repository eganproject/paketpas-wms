<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\HasApprovalWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dokumen penyesuaian stok.
 *
 * Dipakai saat saldo tercatat tidak lagi sama dengan barang di rak — hasil
 * stok opname, temuan barang rusak, atau koreksi salah input. Stok baru
 * berubah setelah dokumennya disetujui, sama seperti dokumen gudang lain.
 */
class StockAdjustment extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use \App\Models\Concerns\BelongsToWarehouse;

    use FiltersByDate, GeneratesDocumentCode, HasApprovalWorkflow;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    protected $fillable = [
        'code',
        'date',
        'bucket',
        'reason',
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
        return $this->hasMany(StockAdjustmentItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    /* ------------------------------------------------------------ saldo -- */

    /** Saldo yang dikoreksi dokumen ini: layak jual (bawaan) atau rusak. */
    public function stockBucket(): string
    {
        return $this->bucket === StockMovement::BUCKET_DAMAGED
            ? StockMovement::BUCKET_DAMAGED
            : StockMovement::BUCKET_GOOD;
    }

    public function isForDamaged(): bool
    {
        return $this->stockBucket() === StockMovement::BUCKET_DAMAGED;
    }

    /** Kolom saldo pada tabel barang yang dikoreksi dokumen ini. */
    public function stockColumn(): string
    {
        return static::columnFor($this->stockBucket());
    }

    public static function columnFor(?string $bucket): string
    {
        return $bucket === StockMovement::BUCKET_DAMAGED ? 'damaged_stock' : 'stock';
    }

    public function bucketLabel(): string
    {
        return static::buckets()[$this->stockBucket()];
    }

    /**
     * @return array<string, string>
     */
    public static function buckets(): array
    {
        return [
            StockMovement::BUCKET_GOOD => 'Stok layak jual',
            StockMovement::BUCKET_DAMAGED => 'Stok karantina',
        ];
    }

    /**
     * Nilai turunan yang dibaca tampilan Next.js (lihat ViewDataSerializer).
     *
     * Tidak pernah memuat relasi: angka per baris hanya dihitung bila
     * barisnya memang sudah dimuat.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $loaded = $this->relationLoaded('items');

        return [
            'status_label' => $this->statusLabel(),
            'status_variant' => $this->statusVariant(),
            'is_editable' => $this->isEditable(),
            'is_draft' => $this->isDraft(),
            'is_pending' => $this->isPending(),
            'is_rejected' => $this->isRejected(),
            'is_posted' => $this->isPosted(),
            'bucket_label' => $this->bucketLabel(),
            'is_for_damaged' => $this->isForDamaged(),
            'increase_quantity' => $loaded ? $this->increaseQuantity() : null,
            'decrease_quantity' => $loaded ? $this->decreaseQuantity() : null,
            'changed_count' => $loaded ? $this->changedItems()->count() : null,
            'posting_blockers' => $loaded ? $this->postingBlockers() : null,
        ];
    }

    /** Baris yang menambah stok. */
    public function increaseQuantity(): int
    {
        return (int) $this->items->sum(fn (StockAdjustmentItem $item) => max(0, $item->difference()));
    }

    /** Baris yang mengurangi stok. */
    public function decreaseQuantity(): int
    {
        return (int) $this->items->sum(fn (StockAdjustmentItem $item) => max(0, -$item->difference()));
    }

    /**
     * Baris yang benar-benar berubah. Baris tanpa selisih tidak menghasilkan
     * pergerakan stok apa pun.
     */
    public function changedItems()
    {
        return $this->items->filter(fn (StockAdjustmentItem $item) => $item->difference() !== 0);
    }

    /**
     * @return array<int, string>
     */
    public function postingBlockers(): array
    {
        $blockers = [];

        if ($this->items->isEmpty()) {
            $blockers[] = 'Dokumen belum memiliki baris barang.';
        } elseif ($this->changedItems()->isEmpty()) {
            $blockers[] = 'Tidak ada selisih pada dokumen ini — stok fisik sama dengan tercatat.';
        }

        return $blockers;
    }

    public function isReadyToPost(): bool
    {
        return $this->postingBlockers() === [];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->whereLike('code', "%{$term}%")
                    ->orWhereLike('reason', "%{$term}%")
                    ->orWhereLike('note', "%{$term}%");
            });
        });
    }

    /**
     * Alasan penyesuaian yang tersedia di form.
     *
     * Hitung fisik punya menu Stok Opname dan barang rusak punya menu Barang
     * Rusak, jadi keduanya tidak lagi ditawarkan di sini supaya satu kejadian
     * tidak dicatat lewat dua jalan. Dokumen lama tetap memakai alasannya.
     *
     * @return array<int, string>
     */
    public static function reasons(): array
    {
        return [
            'Barang hilang',
            'Koreksi salah input',
            'Barang ditemukan kembali',
            'Lainnya',
        ];
    }

    /**
     * Alasan yang dulu ada di form. Tetap sah untuk dokumen yang sudah
     * memakainya dan tetap bisa dipakai menyaring daftar.
     *
     * @return array<int, string>
     */
    public static function legacyReasons(): array
    {
        return [
            'Stok opname',
            'Barang rusak / kedaluwarsa',
        ];
    }

    /**
     * Pilihan alasan untuk form: daftar aktif, ditambah alasan lama dokumen
     * ini bila ada, supaya membuka dan menyimpan ulang tidak menghapusnya.
     *
     * @return array<int, string>
     */
    public static function reasonsFor(?self $adjustment): array
    {
        $reasons = static::reasons();

        if ($adjustment?->reason && ! in_array($adjustment->reason, $reasons, true)) {
            array_unshift($reasons, $adjustment->reason);
        }

        return $reasons;
    }

    /**
     * Nomor dokumen berikutnya, contoh: ADJ-202608-0007.
     */
    protected static function codePrefix(): string
    {
        return 'ADJ-'.now()->format('Ym').'-';
    }

    protected function postedLabel(): string
    {
        return 'Disesuaikan';
    }
}
