<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu produk dalam kiriman Salin & Terbitkan Produk beserta log hasilnya.
 *
 * source_ref: "group:{id}" / "product:{id}" (barang Paketpas),
 * "listing:{external_product_id}" (produk toko sumber), atau
 * "publication:{id}" (perbarui dari master).
 * overrides: isian yang diubah di pratinjau (judul, deskripsi, berat, ukuran).
 */
class ListingCopyItem extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Menunggu',
        self::STATUS_PROCESSING => 'Diproses',
        self::STATUS_SUCCESS => 'Berhasil',
        self::STATUS_FAILED => 'Gagal',
        self::STATUS_SKIPPED => 'Dilewati',
    ];

    protected $fillable = [
        'batch_id', 'source_ref', 'source_label', 'overrides', 'status', 'message',
        'target_external_product_id', 'result', 'attempts', 'processed_at',
    ];

    protected $appends = ['status_label'];

    protected function casts(): array
    {
        return [
            'overrides' => 'array',
            'result' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ListingCopyBatch::class, 'batch_id');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }
}
