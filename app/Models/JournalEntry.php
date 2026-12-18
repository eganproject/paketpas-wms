<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class JournalEntry extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    /**
     * Dokumen asal jurnal otomatis dan alamat halamannya.
     *
     * @var array<class-string, array{label: string, path: string|null}>
     */
    public const SOURCES = [
        Inbound::class => ['label' => 'Barang Masuk', 'path' => '/admin/inbounds/'],
        Outbound::class => ['label' => 'Penjualan', 'path' => '/admin/outbounds/'],
        ReturnReceipt::class => ['label' => 'Retur', 'path' => '/admin/returns/'],
        StockAdjustment::class => ['label' => 'Penyesuaian Stok', 'path' => '/admin/adjustments/'],
        StockOpname::class => ['label' => 'Stok Opname', 'path' => '/admin/opnames/'],
        ProductImport::class => ['label' => 'Import Barang', 'path' => null],
        DamagedDisposal::class => ['label' => 'Barang Rusak', 'path' => '/admin/disposals/'],
        MaterialAdjustment::class => ['label' => 'Penyesuaian Bahan', 'path' => '/admin/material-adjustments/'],
        PurchaseReceipt::class => ['label' => 'Penerimaan Pembelian', 'path' => null],
        PurchaseBill::class => ['label' => 'Tagihan Pemasok', 'path' => '/admin/purchase-bills/'],
        PurchasePayment::class => ['label' => 'Pembayaran Pemasok', 'path' => null],
        ProductionOrder::class => ['label' => 'Produksi', 'path' => '/admin/production-orders/'],
        MarketplaceClaim::class => ['label' => 'Klaim Retur & Barang Hilang', 'path' => '/admin/claims/'],
    ];

    protected $fillable = ['code', 'date', 'description', 'source_type', 'source_id', 'purpose', 'is_manual', 'total', 'user_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'is_manual' => 'boolean',
            'total' => 'float',
            'voided_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        $class = $this->source_type ? \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($this->source_type) ?? $this->source_type : null;
        $source = $class ? (self::SOURCES[$class] ?? null) : null;

        return [
            'source_label' => $this->is_manual ? 'Jurnal Umum' : ($source['label'] ?? null),
            'source_url' => $source && $source['path'] && $this->source_id ? $source['path'].$this->source_id : null,
        ];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")->orWhereLike('description', "%{$term}%");
        }));
    }

    protected static function codePrefix(): string
    {
        return 'JU-'.now()->format('Ym').'-';
    }
}
