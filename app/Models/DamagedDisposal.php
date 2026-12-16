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
 * Pengeluaran barang di luar penjualan.
 *
 * Barang tidak boleh menguap begitu saja dari gudang. Setiap unit yang keluar
 * tanpa melewati penjualan harus punya alasan yang tercatat — dibuang,
 * dikembalikan ke pemasok, diperbaiki, atau dipindahkan ke saldo rusak.
 *
 * Dokumen ini menyebut dari saldo mana unitnya diambil. Awalnya ia hanya
 * mengurusi saldo rusak, sehingga barang layak jual yang harus dikembalikan ke
 * pemasok atau dibuang karena kedaluwarsa tidak punya jalan keluar sama sekali.
 */
class DamagedDisposal extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use \App\Models\Concerns\BelongsToWarehouse;

    use FiltersByDate, GeneratesDocumentCode, HasApprovalWorkflow;

    /** Bawaan batas lama ditahan; klien bisa mengubahnya di Pengaturan Modul. */
    public const QUARANTINE_ALERT_DAYS = 30;

    public const SETTING_QUARANTINE_ALERT_DAYS = 'disposals.quarantine_alert_days';

    public const SETTING_QC_DAMAGE_INSTANT = 'disposals.qc_damage_instant';

    /** Barang karantina yang menunggu lebih lama dari ini ditandai perlu diputuskan. */
    public static function quarantineAlertDays(): int
    {
        return max(1, (int) module_setting(self::SETTING_QUARANTINE_ALERT_DAYS));
    }

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const ACTION_DISCARD = 'dibuang';

    public const ACTION_RETURN = 'dikembalikan';

    public const ACTION_REPAIR = 'diperbaiki';

    /** Barang layak jual yang ternyata rusak: pindah saldo, belum keluar gudang. */
    public const ACTION_WRITE_OFF = 'ditandai_rusak';

    /**
     * Rakit ulang: beberapa unit karantina (boleh beda SKU) menjadi barang
     * layak jual, dengan SKU yang sama atau SKU lain. Bahannya keluar dari
     * stok karantina, hasilnya (lihat outputs()) masuk stok layak jual.
     */
    public const ACTION_REWORK = 'dirakit_ulang';

    /* Tindak lanjut retur ke pemasok, setelah dokumennya diproses. */
    public const RETURN_UNSENT = 'belum_dikirim';

    public const RETURN_SENT = 'dikirim';

    public const RETURN_DONE = 'selesai';

    /** Sudah diproses tetapi tidak jadi dikirim; unitnya kembali ke saldo asal. */
    public const RETURN_CANCELLED = 'batal';

    protected $fillable = [
        'code',
        'date',
        'bucket',
        'action',
        'supplier_id',
        'return_status',
        'shipped_at',
        'courier',
        'tracking_number',
        'closed_at',
        'closed_by',
        'close_note',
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
            'shipped_at' => 'date',
            'closed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(DamagedDisposalItem::class);
    }

    /** Hasil Rakit Ulang. Kosong untuk tindakan lain. */
    public function outputs(): HasMany
    {
        return $this->hasMany(DamagedDisposalOutput::class);
    }

    public function isRework(): bool
    {
        return $this->action === self::ACTION_REWORK;
    }

    public function outputQuantity(): int
    {
        return (int) $this->outputs->sum('quantity');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function replacements(): HasMany
    {
        return $this->hasMany(SupplierReplacement::class);
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /* ------------------------------------------- retur ke pemasok -- */

    public function isSupplierReturn(): bool
    {
        return $this->action === self::ACTION_RETURN;
    }

    /** Retur ke pemasok yang sudah diproses dan punya tindak lanjut. */
    public function tracksSupplierReturn(): bool
    {
        return $this->isSupplierReturn() && $this->isPosted() && $this->return_status !== null;
    }

    public function isReturnUnsent(): bool
    {
        return $this->return_status === self::RETURN_UNSENT;
    }

    public function isReturnSent(): bool
    {
        return $this->return_status === self::RETURN_SENT;
    }

    public function isReturnDone(): bool
    {
        return $this->return_status === self::RETURN_DONE;
    }

    public function isReturnCancelled(): bool
    {
        return $this->return_status === self::RETURN_CANCELLED;
    }

    /** Tidak ada lagi yang perlu ditindaklanjuti: selesai atau batal dikirim. */
    public function isReturnClosed(): bool
    {
        return $this->isReturnDone() || $this->isReturnCancelled();
    }

    /** Status yang masih perlu dikejar. */
    public const OPEN_RETURN_STATUSES = [self::RETURN_UNSENT, self::RETURN_SENT];

    /**
     * Retur terlambat: sudah di pemasok lebih lama dari batas hari, atau
     * sudah diproses tetapi tidak juga dikirim selama batas yang sama.
     */
    public function isReturnOverdue(?int $days = null): bool
    {
        $cutoff = now()->startOfDay()->subDays($days ?? AppSetting::supplierReturnAlertDays());

        return match ($this->return_status) {
            self::RETURN_SENT => $this->shipped_at !== null && $this->shipped_at->lte($cutoff),
            self::RETURN_UNSENT => $this->date !== null && $this->date->lte($cutoff),
            default => false,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function returnStatuses(): array
    {
        return [
            self::RETURN_UNSENT => 'Belum dikirim',
            self::RETURN_SENT => 'Dikirim, menunggu pemasok',
            self::RETURN_DONE => 'Selesai',
            self::RETURN_CANCELLED => 'Batal dikirim',
        ];
    }

    public function returnStatusLabel(): string
    {
        return self::returnStatuses()[$this->return_status] ?? '—';
    }

    public function returnStatusVariant(): string
    {
        return match ($this->return_status) {
            self::RETURN_UNSENT => 'warning',
            self::RETURN_SENT => 'info',
            self::RETURN_DONE => 'success',
            self::RETURN_CANCELLED => 'outline',
            default => 'outline',
        };
    }

    /** Hari sejak dikirim ke pemasok, selama belum selesai. */
    public function daysWithSupplier(): ?int
    {
        if (! $this->isReturnSent() || ! $this->shipped_at) {
            return null;
        }

        return (int) $this->shipped_at->startOfDay()->diffInDays(now()->startOfDay());
    }

    public function replacedQuantity(): int
    {
        return (int) $this->items->sum('replaced_quantity');
    }

    public function rejectedQuantity(): int
    {
        return (int) $this->items->sum('rejected_quantity');
    }

    public function outstandingQuantity(): int
    {
        return (int) $this->items->sum(fn (DamagedDisposalItem $item) => $item->outstandingQuantity());
    }

    public function scopeSupplierReturns(Builder $query): Builder
    {
        return $query->where('action', self::ACTION_RETURN)->whereNotNull('return_status');
    }

    public function scopeOpenSupplierReturns(Builder $query): Builder
    {
        return $query->supplierReturns()->whereIn('return_status', self::OPEN_RETURN_STATUSES);
    }

    /** Jumlah retur terlambat, dihitung sekali per permintaan (lonceng + Beranda). */
    public static function overdueCount(): int
    {
        $attributes = request()->attributes;

        if (! $attributes->has('overdue_supplier_returns')) {
            $attributes->set('overdue_supplier_returns', static::overdueSupplierReturns()->count());
        }

        return (int) $attributes->get('overdue_supplier_returns');
    }

    /** Kebalikan isReturnOverdue() dalam bentuk kueri. */
    public function scopeOverdueSupplierReturns(Builder $query, ?int $days = null): Builder
    {
        $cutoff = now()->startOfDay()->subDays($days ?? AppSetting::supplierReturnAlertDays())->toDateString();

        return $query->supplierReturns()->where(function (Builder $query) use ($cutoff) {
            $query->where(fn (Builder $query) => $query->where('return_status', self::RETURN_SENT)->whereDate('shipped_at', '<=', $cutoff))
                ->orWhere(fn (Builder $query) => $query->where('return_status', self::RETURN_UNSENT)->whereDate('date', '<=', $cutoff));
        });
    }

    /**
     * Nilai turunan yang dibaca tampilan Next.js (lihat ViewDataSerializer).
     *
     * Tidak pernah memuat relasi: jumlah unit hanya dihitung dari baris yang
     * sudah dimuat atau dari hasil withSum.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $items = $this->relationLoaded('items');
        $sum = fn (string $key) => array_key_exists($key, $this->attributes) ? (int) $this->attributes[$key] : null;

        $sent = $items ? $this->totalQuantity() : $sum('items_sum_quantity');
        $replaced = $items ? $this->replacedQuantity() : $sum('items_sum_replaced_quantity');
        $rejected = $items ? $this->rejectedQuantity() : $sum('items_sum_rejected_quantity');
        $cancelled = $items ? (int) $this->items->sum('cancelled_quantity') : $sum('items_sum_cancelled_quantity');

        return [
            'status_label' => $this->statusLabel(),
            'status_variant' => $this->statusVariant(),
            'is_editable' => $this->isEditable(),
            'is_draft' => $this->isDraft(),
            'is_pending' => $this->isPending(),
            'is_rejected' => $this->isRejected(),
            'is_posted' => $this->isPosted(),
            'bucket_label' => $this->bucketLabel(),
            'is_from_damaged' => $this->isFromDamaged(),
            'action_label' => $this->actionLabel(),
            'leaves_the_warehouse' => $this->leavesTheWarehouse(),
            'posted_summary' => $this->postedSummary(),
            'tracks_supplier_return' => $this->tracksSupplierReturn(),
            'return_status_label' => $this->return_status ? $this->returnStatusLabel() : null,
            'return_status_variant' => $this->returnStatusVariant(),
            'is_return_unsent' => $this->isReturnUnsent(),
            'is_return_sent' => $this->isReturnSent(),
            'is_return_done' => $this->isReturnDone(),
            'is_return_cancelled' => $this->isReturnCancelled(),
            'is_return_closed' => $this->isReturnClosed(),
            'days_with_supplier' => $this->daysWithSupplier(),
            'total_quantity' => $sent,
            'replaced_quantity' => $replaced,
            'rejected_quantity' => $rejected,
            'outstanding_quantity' => $sent === null ? null : max(0, $sent - (int) $replaced - (int) $rejected - (int) $cancelled),
            'posting_blockers' => $items ? $this->postingBlockers() : null,
            'is_rework' => $this->isRework(),
            'output_quantity' => $this->relationLoaded('outputs') ? $this->outputQuantity() : null,
        ];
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

    /** Saldo yang unitnya diambil. */
    public function sourceBucket(): string
    {
        return $this->bucket === StockMovement::BUCKET_GOOD
            ? StockMovement::BUCKET_GOOD
            : StockMovement::BUCKET_DAMAGED;
    }

    /**
     * Saldo yang menerima unitnya, bila memang tidak benar-benar keluar gudang.
     *
     * Perbaikan memulangkan barang rusak menjadi layak jual; penandaan rusak
     * melakukan kebalikannya. Selebihnya barang pergi untuk selamanya, dan
     * tidak ada saldo yang menerimanya.
     */
    public function targetBucket(): ?string
    {
        return match ($this->action) {
            self::ACTION_REPAIR => StockMovement::BUCKET_GOOD,
            self::ACTION_WRITE_OFF => StockMovement::BUCKET_DAMAGED,
            default => null,
        };
    }

    public function isFromDamaged(): bool
    {
        return $this->sourceBucket() === StockMovement::BUCKET_DAMAGED;
    }

    public function bucketLabel(): string
    {
        return $this->isFromDamaged() ? 'Stok karantina' : 'Stok layak jual';
    }

    /**
     * Unitnya benar-benar meninggalkan gudang, bukan sekadar berpindah saldo.
     * Rakit ulang tidak: bahannya habis, tetapi hasilnya tetap di gudang.
     */
    public function leavesTheWarehouse(): bool
    {
        return $this->targetBucket() === null && ! $this->isRework();
    }

    /**
     * Barang yang diperbaiki atau dirakit ulang kembali menjadi layak jual.
     */
    public function returnsToSellableStock(): bool
    {
        return $this->targetBucket() === StockMovement::BUCKET_GOOD || $this->isRework();
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function actionLabel(): string
    {
        return self::actions()[$this->action] ?? $this->action;
    }

    /**
     * Seluruh tindakan yang dikenal.
     *
     * @return array<string, string>
     */
    public static function actions(): array
    {
        return [
            self::ACTION_DISCARD => 'Dibuang / dimusnahkan',
            self::ACTION_RETURN => 'Dikembalikan ke pemasok',
            self::ACTION_REPAIR => 'Diperbaiki jadi layak jual',
            self::ACTION_REWORK => 'Dirakit ulang jadi barang bagus',
            self::ACTION_WRITE_OFF => 'Dipindahkan ke stok karantina',
        ];
    }

    /**
     * Tindakan yang masuk akal bagi saldo tertentu.
     *
     * Memperbaiki barang yang memang layak jual tidak punya arti, begitu pula
     * menandai rusak sesuatu yang sudah tercatat rusak.
     *
     * @return array<string, string>
     */
    public static function actionsFor(?string $bucket): array
    {
        $shared = [
            self::ACTION_DISCARD => self::actions()[self::ACTION_DISCARD],
            self::ACTION_RETURN => self::actions()[self::ACTION_RETURN],
        ];

        return match ($bucket) {
            StockMovement::BUCKET_GOOD => $shared + [
                self::ACTION_WRITE_OFF => self::actions()[self::ACTION_WRITE_OFF],
            ],
            StockMovement::BUCKET_DAMAGED => $shared + [
                self::ACTION_REPAIR => self::actions()[self::ACTION_REPAIR],
                self::ACTION_REWORK => self::actions()[self::ACTION_REWORK],
            ],
            default => [],
        };
    }

    /**
     * Kalimat yang menjelaskan apa yang terjadi pada saldo. Sebelum diproses
     * kalimatnya berbentuk rencana, supaya draft tidak terbaca seolah stoknya
     * sudah bergerak.
     */
    public function postedSummary(): string
    {
        $done = $this->isPosted();

        if ($this->isRework()) {
            return $done
                ? 'Bahan keluar dari stok karantina, hasil rakitan masuk stok layak jual.'
                : 'Saat diproses, bahan keluar dari stok karantina dan hasil rakitan masuk stok layak jual.';
        }

        return match ($this->targetBucket()) {
            StockMovement::BUCKET_GOOD => $done
                ? 'Stok karantina berkurang, stok layak jual bertambah.'
                : 'Saat diproses, stok karantina berkurang dan stok layak jual bertambah.',
            StockMovement::BUCKET_DAMAGED => $done
                ? 'Stok layak jual berkurang, stok karantina bertambah.'
                : 'Saat diproses, stok layak jual berkurang dan stok karantina bertambah.',
            default => match (true) {
                $done && $this->isFromDamaged() => 'Stok karantina sudah berkurang.',
                $done => 'Stok layak jual sudah berkurang.',
                $this->isFromDamaged() => 'Saat diproses, stok karantina berkurang.',
                default => 'Saat diproses, stok layak jual berkurang.',
            },
        };
    }

    /**
     * @return array<int, string>
     */
    public function postingBlockers(): array
    {
        $blockers = [];

        if ($this->items->isEmpty()) {
            $blockers[] = 'Dokumen belum memiliki baris barang.';
        }

        // Penjagaan kedua, seandainya data tersimpan dari jalur lain: tindakan
        // dan saldo asal harus tetap cocok saat dokumen benar-benar diposting.
        if (! array_key_exists($this->action, static::actionsFor($this->sourceBucket()))) {
            $blockers[] = "Tindakan \"{$this->actionLabel()}\" tidak berlaku untuk {$this->bucketLabel()}.";
        }

        // Rakit ulang tanpa hasil sama saja membuang bahannya diam-diam.
        if ($this->isRework()) {
            $outputs = $this->relationLoaded('outputs') ? $this->outputs : $this->outputs()->get();

            if ($outputs->sum('quantity') < 1) {
                $blockers[] = 'Rakit ulang belum punya hasil. Isi barang jadi yang masuk stok layak jual.';
            }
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
                    ->orWhereLike('note', "%{$term}%")
                    ->orWhereHas('supplier', fn (Builder $query) => $query->whereLike('name', "%{$term}%"));
            });
        });
    }

    /**
     * Nomor dokumen berikutnya, contoh: RSK-202608-0007.
     */
    protected static function codePrefix(): string
    {
        return 'RSK-'.now()->format('Ym').'-';
    }

    /**
     * Retur ke pemasok yang stoknya sudah keluar tetapi masih menunggu
     * pemasok belum boleh terbaca "Selesai".
     */
    protected function postedLabel(): string
    {
        return $this->tracksSupplierReturn() && ! $this->isReturnClosed() ? 'Diproses' : 'Selesai';
    }
}
