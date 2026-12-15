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
 * Penerimaan retur: barang yang kembali dari pembeli ke gudang.
 */
class ReturnReceipt extends Model
{
    use \App\Tenancy\BelongsToTenant;

    use FiltersByDate, GeneratesDocumentCode, HasApprovalWorkflow;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const TYPE_REGULAR = 'regular';

    public const TYPE_MARKETPLACE = 'marketplace';

    /** Tindak lanjut barang bukan milik kita. */
    public const FOREIGN_OPEN = 'open';

    public const FOREIGN_CLAIMED = 'claimed';

    public const FOREIGN_DONE = 'done';

    protected $fillable = [
        'code',
        'date',
        'type',
        'sender',
        'marketplace',
        'tracking_number',
        'shipment_order_id',
        'reference',
        'reason',
        'note',
        'foreign_status',
        'foreign_note',
        'foreign_updated_at',
        'foreign_updated_by',
        'status',
        'resi_verified_at',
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
            'resi_verified_at' => 'datetime',
            'foreign_updated_at' => 'datetime',
            'posted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Lewat model, bukan cascade database, supaya fotonya ikut terhapus.
        static::deleting(function (self $return) {
            $return->foreignItems()->get()->each->delete();
        });
    }

    /** Barang bukan milik kita yang ikut di paket ini. Tidak masuk stok. */
    public function foreignItems(): HasMany
    {
        return $this->hasMany(ReturnReceiptForeignItem::class);
    }

    /**
     * @return array<string, string>
     */
    public static function foreignStatuses(): array
    {
        return [
            self::FOREIGN_OPEN => 'Belum ditindak',
            self::FOREIGN_CLAIMED => 'Diajukan klaim',
            self::FOREIGN_DONE => 'Selesai',
        ];
    }

    public function foreignStatusLabel(): ?string
    {
        return self::foreignStatuses()[$this->foreign_status] ?? null;
    }

    public function foreignStatusVariant(): string
    {
        return match ($this->foreign_status) {
            self::FOREIGN_OPEN => 'danger',
            self::FOREIGN_CLAIMED => 'warning',
            self::FOREIGN_DONE => 'success',
            default => 'neutral',
        };
    }

    public function foreignQuantity(): int
    {
        return (int) $this->foreignItems->sum('quantity');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturnReceiptItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function shipmentOrder(): BelongsTo
    {
        return $this->belongsTo(ShipmentOrder::class);
    }

    /**
     * Peringatan bila resi retur ini belum pernah dikirim lewat sistem.
     *
     * Bisa saja wajar — pesanan dari sebelum gudang memakai sistem ini — jadi
     * tidak ditolak. Tetapi stok bertambah saat diterima, sehingga petugas
     * perlu memastikan barangnya memang pernah keluar.
     */
    public static function neverShippedWarning(?ShipmentOrder $order): ?string
    {
        if (! $order || $order->stage() === ShipmentOrder::STAGE_SHIPPED) {
            return null;
        }

        // Dibatalkan setelah serah terima: stoknya sudah dikembalikan saat
        // pengiriman dibatalkan. Menerima retur lagi berarti stok bertambah
        // dua kali untuk paket yang sama.
        if ($order->isCancelled() && $order->outbound?->wasReversed()) {
            return 'Pengiriman resi ini sudah dibatalkan dan stoknya sudah dikembalikan ke rak. '
                .'Jangan terima sebagai retur, karena stok akan bertambah dua kali. Hapus draft retur ini.';
        }

        return 'Resi ini belum pernah dikirim dari sistem (tahap: '.$order->stageLabel().'). '
            .'Pastikan barangnya memang pernah keluar, mis. pesanan dari sebelum memakai sistem ini. Stok akan bertambah saat retur diterima.';
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function isMarketplace(): bool
    {
        return $this->type === self::TYPE_MARKETPLACE;
    }

    public function isResiVerified(): bool
    {
        return $this->resi_verified_at !== null;
    }

    /**
     * Retur marketplace selalu datang lewat kurir sehingga resinya wajib
     * discan. Retur non-marketplace hanya wajib bila nomor resi diisi —
     * barang yang diantar langsung ke gudang tidak punya resi.
     */
    public function requiresResiScan(): bool
    {
        return $this->isMarketplace() || filled($this->tracking_number);
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function goodQuantity(): int
    {
        return (int) $this->items->sum('good_quantity');
    }

    public function damagedQuantity(): int
    {
        return (int) $this->items->sum('damaged_quantity');
    }

    /**
     * Barang yang tercatat pada resi tetapi tidak ditemukan di dalam paket.
     */
    public function missingQuantity(): int
    {
        return (int) $this->items->sum(fn (ReturnReceiptItem $item) => $item->missingQuantity());
    }

    public function hasMissing(): bool
    {
        return $this->missingQuantity() > 0;
    }

    /**
     * Alasan dokumen belum boleh diproses. Kosong berarti siap diterima.
     *
     * @return array<int, string>
     */
    public function postingBlockers(): array
    {
        $blockers = [];

        // Paket yang isinya seluruhnya barang asing tetap boleh diterima:
        // dokumennya menjadi bukti klaim, stok tidak berubah.
        if ($this->items->isEmpty() && ! $this->foreignItems()->exists()) {
            $blockers[] = 'Dokumen belum memiliki baris barang.';
        }

        if ($this->requiresResiScan() && ! $this->isResiVerified()) {
            $blockers[] = 'Resi retur belum discan dan diverifikasi.';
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
                    ->orWhereLike('sender', "%{$term}%")
                    ->orWhereLike('tracking_number', "%{$term}%")
                    ->orWhereLike('reference', "%{$term}%");
            });
        });
    }

    /**
     * Alasan retur yang tersedia di form.
     *
     * @return array<int, string>
     */
    public static function reasons(): array
    {
        return [
            'Barang rusak',
            'Salah kirim',
            'Tidak sesuai pesanan',
            'Pesanan dibatalkan',
            'Pembeli berubah pikiran',
            'Lainnya',
        ];
    }

    /**
     * Nomor dokumen berikutnya, contoh: RET-202608-0007.
     */
    protected static function codePrefix(): string
    {
        return 'RET-'.now()->format('Ym').'-';
    }

    protected function postedLabel(): string
    {
        return 'Diterima';
    }
}
