<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Retur marketplace yang terbaca dari API, beserta dokumen retur gudang
 * yang disiapkan untuknya (lihat App\Channels\ChannelReturnLinker).
 */
class ChannelReturn extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    /** Barang belum dikirim balik pembeli (belum ada resi retur). */
    public const LINK_WAITING = 'waiting';

    /** Ada barang retur yang belum dipasangkan ke SKU internal. */
    public const LINK_NEEDS_MAPPING = 'needs_mapping';

    /** Sudah punya dokumen retur gudang. */
    public const LINK_LINKED = 'linked';

    /** Retur tanpa barang kembali (refund saja, dibatalkan). */
    public const LINK_NOT_NEEDED = 'not_needed';

    /** Dokumen yang disiapkan dihapus gudang: tidak dibuat ulang. */
    public const LINK_DISMISSED = 'dismissed';

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'return_receipt_id' => ReturnReceipt::class,
    ];

    protected $fillable = [
        'channel_account_id', 'external_return_id', 'external_order_id', 'status', 'reason',
        'needs_goods_back', 'is_final', 'tracking_number', 'refund_amount', 'items',
        'external_created_at', 'external_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'needs_goods_back' => 'boolean',
            'is_final' => 'boolean',
            'refund_amount' => 'decimal:2',
            'items' => 'array',
            'linked_at' => 'datetime',
            'external_created_at' => 'datetime',
            'external_updated_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function returnReceipt(): BelongsTo
    {
        return $this->belongsTo(ReturnReceipt::class);
    }

    /** Retur yang masih bisa berubah menjadi dokumen gudang. */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereIn('link_status', [self::LINK_WAITING, self::LINK_NEEDS_MAPPING]);
    }

    /**
     * Label dan jumlah barang untuk tampilan Next.js (sama dengan Blade).
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return [
            'link_label' => self::linkLabels()[$this->link_status] ?? null,
            'reason_label' => self::reasonLabels()[$this->reason] ?? $this->reason,
            'item_quantity' => (int) collect($this->items ?? [])->sum('quantity'),
        ];
    }

    /** @return array<string, string> */
    public static function linkLabels(): array
    {
        return [
            self::LINK_WAITING => 'Menunggu resi retur',
            self::LINK_NEEDS_MAPPING => 'Perlu pemetaan SKU',
            self::LINK_LINKED => 'Dokumen retur siap',
            self::LINK_NOT_NEEDED => 'Tanpa barang kembali',
            self::LINK_DISMISSED => 'Dokumen dihapus gudang',
        ];
    }

    /** @return array<string, string> */
    public static function reasonLabels(): array
    {
        return [
            'failed_delivery' => 'Gagal kirim',
            'wrong_item' => 'Salah kirim',
            'damaged' => 'Barang rusak',
            'not_as_described' => 'Tidak sesuai deskripsi',
            'changed_mind' => 'Berubah pikiran',
            'missing' => 'Barang kurang',
            'wrong_size' => 'Salah ukuran',
            'other' => 'Lainnya',
        ];
    }
}
