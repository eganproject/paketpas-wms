<?php

namespace App\Models;

use App\Tenancy\TenantDB;
use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\HasApprovalWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Outbound extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use \App\Models\Concerns\BelongsToWarehouse;

    use FiltersByDate, GeneratesDocumentCode, HasApprovalWorkflow;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const TYPE_REGULAR = 'regular';

    public const TYPE_MARKETPLACE = 'marketplace';

    /* ----------------------------------------------------------- tahapan -- */

    /** Resi paket belum dicocokkan di stasiun packing. */
    public const STAGE_NEED_RESI = 'perlu_resi';

    /** Resi sudah cocok, tetapi dokumennya tidak punya baris barang. */
    public const STAGE_NEED_ITEMS = 'perlu_barang';

    /** Isi paket sedang diperiksa satu per satu. */
    public const STAGE_SCANNING = 'scan_barang';

    /** Lengkap discan, menunggu diserahkan ke kurir. */
    public const STAGE_HANDOVER = 'serah_terima';

    /**
     * Sempat diserahkan ke kurir, lalu pesanannya batal pada hari yang sama:
     * stoknya sudah dikembalikan, dokumennya disimpan sebagai jejak kartu
     * stok. Bukan pekerjaan yang menunggu siapa pun.
     */
    public const STAGE_CANCELLED = 'batal';

    /**
     * Nilai tahap lama yang mungkin masih tersimpan di bookmark atau tautan.
     * Tahap tidak pernah disimpan di database, jadi cukup diterjemahkan di sini.
     */
    public const LEGACY_STAGES = ['siap_kirim' => self::STAGE_HANDOVER];

    protected $fillable = [
        'code',
        'date',
        'type',
        'recipient',
        'tracking_number',
        'shipment_order_id',
        'note',
        'sale_amount',
        'status',
        'resi_verified_at',
        'posted_at',
        'reversed_at',
        'reversed_by',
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
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * Jaga shipment_orders.shipped_at tetap sesuai dokumen kirimnya: saat
     * dikirim, dibatalkan, dipindah ke resi lain, atau dihapus.
     */
    protected static function booted(): void
    {
        static::saved(function (Outbound $outbound) {
            if ($outbound->wasRecentlyCreated || $outbound->wasChanged(['status', 'posted_at', 'shipment_order_id'])) {
                ShipmentOrder::syncShipped([$outbound->shipment_order_id, $outbound->getOriginal('shipment_order_id')]);
            }
        });

        static::deleted(fn (Outbound $outbound) => ShipmentOrder::syncShipped([$outbound->shipment_order_id]));
    }

    public function items(): HasMany
    {
        return $this->hasMany(OutboundItem::class);
    }

    /**
     * Paket bundling yang dipesan pada dokumen ini.
     *
     * Sekadar penjelasan asal-usul baris barang — stoknya tetap bergerak
     * lewat items, yang isinya barang nyata.
     */
    public function bundles(): HasMany
    {
        return $this->hasMany(OutboundBundle::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shipmentOrder(): BelongsTo
    {
        return $this->belongsTo(ShipmentOrder::class);
    }

    /**
     * Nama marketplace, dibaca dari pesanan gudang yang tertaut.
     *
     * Tidak lagi diketik di form: satu sumber saja supaya tidak ada dua nilai
     * yang bisa saling berbeda. Muat relasi shipmentOrder bila dipakai di daftar.
     */
    protected function marketplace(): Attribute
    {
        return Attribute::get(fn () => $this->isMarketplace() ? $this->shipmentOrder?->marketplace : null);
    }

    public function scopeFromMarketplace(Builder $query, ?string $marketplace): Builder
    {
        return $query->when(filled($marketplace), fn (Builder $query) => $query
            ->whereHas('shipmentOrder', fn (Builder $orders) => $orders->where('marketplace', $marketplace)));
    }

    /**
     * Baris barang yang bukan berasal dari paket.
     *
     * Baris dokumen tidak menyimpan asal-usulnya — satu barang bisa datang
     * dari paket sekaligus dipesan satuan, dan memisahkannya menjadi dua baris
     * akan merusak stasiun scan. Sisanya karena itu dihitung: unit yang
     * dijanjikan paket dikurangkan dari tiap baris, dan yang tersisa memang
     * yang dipesan lepas.
     *
     * Dipakai editor dokumen, supaya menyunting paket tidak berubah menjadi
     * menyunting isinya satu per satu.
     *
     * Dikembalikan sebagai baris yang belum tersimpan, bukan larik, supaya
     * editor baris dokumen menerimanya persis seperti baris biasa.
     *
     * @return \Illuminate\Support\Collection<int, OutboundItem>
     */
    public function looseItems(): \Illuminate\Support\Collection
    {
        $this->loadMissing('items', 'bundles');

        $fromBundles = [];

        foreach ($this->bundles as $bundle) {
            foreach ($bundle->composition as $line) {
                $id = (int) $line['product_id'];
                $fromBundles[$id] = ($fromBundles[$id] ?? 0) + ((int) $line['quantity'] * $bundle->quantity);
            }
        }

        return $this->items
            ->map(fn (OutboundItem $item) => new OutboundItem([
                'product_id' => $item->product_id,
                // Tidak pernah negatif: bila resepnya berubah setelah dokumen
                // dibentuk, sisanya bisa terhitung minus — dan yang benar saat
                // itu adalah "tidak ada yang lepas", bukan utang.
                'quantity' => max(0, $item->quantity - ($fromBundles[$item->product_id] ?? 0)),
                'note' => $item->note,
            ]))
            ->filter(fn (OutboundItem $item) => $item->quantity > 0)
            ->values();
    }

    /**
     * Nilai turunan yang dibaca tampilan Next.js (lihat ViewDataSerializer).
     *
     * Tidak pernah memuat relasi: nilai yang membutuhkan baris barang atau
     * pesanan marketplace hanya dihitung bila relasinya (atau hasil withSum)
     * sudah dimuat, selain itu dikirim null.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $itemsLoaded = $this->relationLoaded('items');
        $orderLoaded = $this->relationLoaded('shipmentOrder');
        $order = $orderLoaded ? $this->getRelation('shipmentOrder') : null;
        $countsKnown = $itemsLoaded || (array_key_exists('items_sum_quantity', $this->attributes)
            && array_key_exists('items_sum_scanned_quantity', $this->attributes));

        // stage() hanya menyentuh pesanan untuk dokumen draft yang pernah
        // dibalik, dan hanya menghitung unit untuk draft marketplace yang
        // resinya sudah diverifikasi.
        $stageKnown = ! $this->isDraft() || (
            (! $this->wasReversed() || $orderLoaded)
            && (! $this->isMarketplace() || ! $this->isResiVerified() || $countsKnown)
        );
        $stage = $stageKnown ? $this->stage() : null;

        $blockers = $itemsLoaded && (! $this->isMarketplace() || $orderLoaded)
            ? $this->postingBlockers()
            : null;

        return [
            'status_label' => $this->statusLabel(),
            'status_variant' => $this->statusVariant(),
            'is_editable' => $this->isEditable(),
            'is_draft' => $this->isDraft(),
            'is_pending' => $this->isPending(),
            'is_rejected' => $this->isRejected(),
            'is_posted' => $this->isPosted(),
            'is_marketplace' => $this->isMarketplace(),
            'is_resi_verified' => $this->isResiVerified(),
            'uses_packing_flow' => $this->usesPackingFlow(),
            'packing_code' => $this->packingCode(),
            'was_reversed' => $this->wasReversed(),
            'document_label' => $this->documentLabel(),
            'marketplace' => $this->isMarketplace() && $order ? $order->marketplace : null,
            'is_order_cancelled' => $orderLoaded ? (bool) $order?->isCancelled() : null,
            'stage' => $stage,
            'stage_label' => $stage ? self::stages()[$stage]['label'] : null,
            'stage_variant' => $stage ? self::stages()[$stage]['variant'] : null,
            'total_quantity' => $countsKnown ? $this->totalQuantity() : null,
            'total_scanned' => $countsKnown ? $this->totalScanned() : null,
            'scan_percentage' => $countsKnown ? $this->scanPercentage() : null,
            'is_fully_scanned' => $itemsLoaded ? $this->isFullyScanned() : null,
            'posting_blockers' => $blockers,
            'is_ready_to_post' => $blockers === null ? null : $blockers === [],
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

    /** Pernah dikirim lalu dibatalkan; stoknya sudah dikembalikan. */
    public function wasReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    /** Hari paket ini selesai di-QC kemas (resi discan di stasiun packing). */
    public function qcDate(): ?\Illuminate\Support\Carbon
    {
        return $this->resi_verified_at ?? $this->created_at;
    }

    /** Dikirim, lalu dibatalkan; stoknya sudah kembali. */
    public function isCancelledAfterHandover(): bool
    {
        return $this->wasReversed() && (bool) $this->shipmentOrder?->isCancelled();
    }

    public function isMarketplace(): bool
    {
        return $this->type === self::TYPE_MARKETPLACE;
    }

    /**
     * Dokumen yang dikemas lewat QC Kemas lalu Serah Terima: semua paket
     * marketplace, dan Penjualan Manual yang nomor dokumennya sudah discan
     * di QC Kemas (resi_verified_at terisi). Penjualan Manual yang belum
     * pernah discan tetap bisa diajukan langsung dari dokumennya.
     */
    public function usesPackingFlow(): bool
    {
        return $this->isMarketplace() || $this->isResiVerified();
    }

    /** Yang tertulis di label: nomor resi, atau nomor dokumen Penjualan Manual. */
    public function packingCode(): string
    {
        return (string) ($this->tracking_number ?: $this->code);
    }

    /**
     * Nama jenis dokumen untuk pesan dan judul halaman.
     */
    public function documentLabel(): string
    {
        return $this->isMarketplace() ? 'Pengiriman pesanan' : 'Penjualan manual';
    }

    public function isResiVerified(): bool
    {
        return $this->resi_verified_at !== null;
    }

    /**
     * Seluruh baris barang sudah discan sesuai jumlah yang diminta.
     */
    public function isFullyScanned(): bool
    {
        return $this->items->every(fn (OutboundItem $item) => $item->isFullyScanned());
    }

    /**
     * Unit yang diminta dokumen.
     *
     * Hasil withSum dipakai bila ada, supaya daftar tidak perlu memuat baris
     * barang satu per satu hanya untuk menghitung badge.
     */
    public function totalQuantity(): int
    {
        return $this->summed('items_sum_quantity', 'quantity');
    }

    public function totalScanned(): int
    {
        return $this->summed('items_sum_scanned_quantity', 'scanned_quantity');
    }

    /**
     * Baca hasil withSum bila kuerinya memang memintanya.
     *
     * Keberadaan kuncinya yang diperiksa, bukan nilainya: dokumen tanpa baris
     * barang menghasilkan null, dan `??` akan menganggapnya belum dihitung lalu
     * memuat relasinya satu per satu — persis N+1 yang withSum hindari.
     */
    protected function summed(string $aggregate, string $column): int
    {
        if (array_key_exists($aggregate, $this->attributes)) {
            return (int) $this->attributes[$aggregate];
        }

        return (int) $this->items->sum($column);
    }

    public function scanPercentage(): int
    {
        $total = $this->totalQuantity();

        return $total > 0 ? (int) round($this->totalScanned() / $total * 100) : 0;
    }

    /**
     * Alasan dokumen belum boleh diproses. Kosong berarti boleh diserahterimakan.
     *
     * @return array<int, string>
     */
    public function postingBlockers(): array
    {
        $blockers = [];

        if ($this->items->isEmpty()) {
            $blockers[] = 'Dokumen belum memiliki baris barang.';
        }

        if ($this->usesPackingFlow()) {
            if (! $this->isResiVerified()) {
                $blockers[] = 'Resi belum discan dan diverifikasi.';
            }

            if (! $this->isFullyScanned()) {
                $blockers[] = 'Masih ada barang yang belum selesai discan.';
            }

            // Pesanan yang sudah dibatalkan tidak boleh ikut terkirim lewat
            // tombol setujui di halaman dokumen.
            if ($this->shipmentOrder?->isCancelled()) {
                $blockers[] = 'Pesanannya sudah dibatalkan. Kembalikan barang ke rak.';
            }
        }

        return $blockers;
    }

    public function isReadyToPost(): bool
    {
        return $this->postingBlockers() === [];
    }

    /* ----------------------------------------------------------- tahapan -- */

    /**
     * Tahap yang sedang dijalani dokumen — bukan sekadar nilai kolom status.
     *
     * Kolom status hanya mengenal draft, diajukan, ditolak, dan diposting.
     * Bagi paket marketplace itu terlalu kasar: satu kata "draft" dipakai
     * bersama oleh paket yang belum disentuh sama sekali dan paket yang sudah
     * selesai QC dan sedang mengantre di Serah Terima Paket. Keduanya menuntut
     * tindakan yang sama sekali berbeda, jadi keduanya harus punya nama sendiri.
     *
     * Urutannya penting: keputusan penyetuju selalu didahulukan, supaya
     * penolakan tidak tertutup oleh tahap pemindaian.
     */
    public function stage(): string
    {
        return match (true) {
            $this->isPosted() => self::STATUS_POSTED,
            $this->isPending() => self::STATUS_PENDING,
            $this->isRejected() => self::STATUS_REJECTED,
            $this->isCancelledAfterHandover() => self::STAGE_CANCELLED,
            ! $this->usesPackingFlow() => self::STATUS_DRAFT,
            ! $this->isResiVerified() => self::STAGE_NEED_RESI,
            $this->totalQuantity() < 1 => self::STAGE_NEED_ITEMS,
            $this->totalScanned() < $this->totalQuantity() => self::STAGE_SCANNING,
            default => self::STAGE_HANDOVER,
        };
    }

    /**
     * Nama, warna, dan ikon setiap tahap.
     *
     * @return array<string, array{label: string, variant: string, icon: string}>
     */
    public static function stages(): array
    {
        return [
            self::STATUS_DRAFT => ['label' => 'Draft', 'variant' => 'neutral', 'icon' => 'document'],
            self::STAGE_NEED_RESI => ['label' => 'Perlu scan resi', 'variant' => 'neutral', 'icon' => 'key'],
            self::STAGE_NEED_ITEMS => ['label' => 'Belum ada barang', 'variant' => 'danger', 'icon' => 'warning'],
            self::STAGE_SCANNING => ['label' => 'Scan barang', 'variant' => 'warning', 'icon' => 'key'],
            self::STAGE_HANDOVER => ['label' => 'Menunggu serah terima', 'variant' => 'dark', 'icon' => 'box'],
            self::STATUS_PENDING => ['label' => 'Menunggu persetujuan', 'variant' => 'warning', 'icon' => 'clock'],
            self::STATUS_REJECTED => ['label' => 'Ditolak', 'variant' => 'danger', 'icon' => 'x-circle'],
            self::STATUS_POSTED => ['label' => 'Terkirim', 'variant' => 'success', 'icon' => 'check-circle'],
            self::STAGE_CANCELLED => ['label' => 'Batal setelah dikirim', 'variant' => 'danger', 'icon' => 'x-circle'],
        ];
    }

    /**
     * Tahap yang bisa dialami penjualan manual. Scan barang dan serah terima
     * terjadi bila nomor dokumennya discan di QC Kemas; scan resi dan batal
     * setelah dikirim hanya terjadi pada pesanan marketplace.
     *
     * @return array<string, array{label: string, variant: string, icon: string}>
     */
    public static function manualStages(): array
    {
        return array_intersect_key(self::stages(), array_flip([
            self::STATUS_DRAFT, self::STAGE_SCANNING, self::STAGE_HANDOVER,
            self::STATUS_PENDING, self::STATUS_REJECTED, self::STATUS_POSTED,
        ]));
    }

    public function stageLabel(): string
    {
        return self::stages()[$this->stage()]['label'];
    }

    public function stageVariant(): string
    {
        return self::stages()[$this->stage()]['variant'];
    }

    public function stageIcon(): string
    {
        return self::stages()[$this->stage()]['icon'];
    }

    /**
     * Saring menurut tahap.
     *
     * Setiap pilihan saringan menunjuk tepat satu badge, tanpa tumpang tindih —
     * "Draft" tidak lagi ikut memuat paket marketplace yang sebenarnya sudah
     * menunggu serah terima.
     */
    public function scopeAtStage(Builder $query, ?string $stage): Builder
    {
        $stage = self::LEGACY_STAGES[$stage] ?? $stage;

        return match ($stage) {
            self::STATUS_DRAFT => $query->where('status', self::STATUS_DRAFT)
                ->where('type', self::TYPE_REGULAR)
                ->whereNull('resi_verified_at'),
            self::STAGE_NEED_RESI => $query->stillScanning()->whereNull('resi_verified_at'),
            self::STAGE_NEED_ITEMS => $query->stillScanning()
                ->whereNotNull('resi_verified_at')
                ->whereDoesntHave('items'),
            self::STAGE_SCANNING => $query->stillScanning()
                ->whereNotNull('resi_verified_at')
                ->whereHas('items'),
            self::STAGE_HANDOVER => $query->awaitingHandover(),
            self::STAGE_CANCELLED => $query->where('status', self::STATUS_DRAFT)
                ->whereNotNull('reversed_at')
                ->whereHas('shipmentOrder', fn (Builder $order) => $order->whereNotNull('cancelled_at')),
            self::STATUS_PENDING, self::STATUS_REJECTED, self::STATUS_POSTED => $query->where('status', $stage),
            default => $query,
        };
    }

    /**
     * Dokumen yang pesanannya tidak dibatalkan (termasuk dokumen tanpa pesanan).
     */
    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->whereDoesntHave('shipmentOrder', fn (Builder $order) => $order->whereNotNull('cancelled_at'));
    }

    /**
     * Paket marketplace yang sudah lengkap discan tetapi belum diproses.
     *
     * Ini isi antrean "Serah Terima Paket": stasiun packing hanya memverifikasi isi
     * paket, pengirimannya diputuskan belakangan.
     */
    public function scopeAwaitingHandover(Builder $query): Builder
    {
        // Paket marketplace maupun Penjualan Manual yang sudah lewat QC Kemas
        // (keduanya pasti punya resi_verified_at, disaring di bawah).
        return $query->where('status', self::STATUS_DRAFT)
            // Paket yang batal setelah dikirim sudah selesai urusannya: stoknya
            // kembali dan dokumennya tidak bisa dihapus. Tanpa ini ia menetap
            // di antrean selamanya dengan perintah "hapus dokumen ini".
            ->where(fn (Builder $query) => $query
                ->whereNull('reversed_at')
                ->orWhereDoesntHave('shipmentOrder', fn (Builder $order) => $order->whereNotNull('cancelled_at')))
            ->whereNotNull('resi_verified_at')
            ->whereHas('items')
            ->whereDoesntHave('items', fn (Builder $items) => $items->whereColumn('scanned_quantity', '<', 'quantity'));
    }

    /**
     * Kebalikannya: paket yang scannya belum tuntas.
     */
    public function scopeStillScanning(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('type', self::TYPE_MARKETPLACE)
            ->orWhereNotNull('resi_verified_at'))
            ->where('status', self::STATUS_DRAFT)
            ->where(fn (Builder $query) => $query
                ->whereDoesntHave('items')
                ->orWhereNull('resi_verified_at')
                ->orWhereHas('items', fn (Builder $items) => $items->whereColumn('scanned_quantity', '<', 'quantity')));
    }

    /**
     * Cari dokumen dari kode yang discan: nomor resi dulu, lalu nomor dokumen.
     *
     * Sama seperti pencarian barang, spasi dan besar kecil huruf diabaikan
     * karena scanner sering menyisipkannya. Kode dokumen ikut dicoba supaya
     * paket yang labelnya rusak masih bisa diproses dari nomor cetakannya.
     */
    public static function findByScannedCode(?string $code): ?self
    {
        $trimmed = trim((string) $code);

        if ($trimmed === '') {
            return null;
        }

        // Jalur cepat: kode apa adanya masih memakai indeks. Inilah yang
        // terjadi pada hampir semua scan.
        $exact = static::query()
            ->where(fn (Builder $query) => $query
                ->where('tracking_number', $trimmed)
                ->orWhere('code', $trimmed))
            ->latest('id')
            ->first();

        if ($exact) {
            return $exact;
        }

        // Jalur lambat, hanya ditempuh bila kode mengandung spasi atau beda
        // besar kecil huruf; perbandingan ini tidak bisa memakai indeks.
        $needle = strtoupper(preg_replace('/\s+/', '', $trimmed));

        return static::query()
            ->whereRaw("UPPER(REPLACE(COALESCE(tracking_number, ''), ' ', '')) = ?", [$needle])
            ->orWhereRaw("UPPER(REPLACE(code, ' ', '')) = ?", [$needle])
            ->latest('id')
            ->first();
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->whereLike('code', "%{$term}%")
                    ->orWhereLike('recipient', "%{$term}%")
                    ->orWhereLike('tracking_number', "%{$term}%");
            });
        });
    }

    /**
     * Daftar marketplace yang didukung.
     *
     * @return array<int, string>
     */
    /**
     * Baris barang yang sudah dijanjikan ke pembeli: dokumen yang belum
     * diproses (draft atau menunggu persetujuan).
     *
     * Dokumen milik pesanan yang dibatalkan tidak termasuk — termasuk yang
     * batal setelah serah terima, yang dokumennya kembali ke draft dan
     * disimpan selamanya sebagai jejak kartu stok. Barangnya kembali ke rak,
     * jadi menghitungnya sebagai janji membuat ketersediaan paket terlihat
     * lebih kecil dan laporan restock menyarankan pesan lebih banyak.
     *
     * Satu-satunya definisi "dijanjikan"; ketersediaan paket dan laporan
     * restock sama-sama memakainya.
     */
    public static function committedLines(): \Illuminate\Database\Query\Builder
    {
        return TenantDB::table('outbound_items as oi')
            ->join('outbounds as o', 'o.id', '=', 'oi.outbound_id')
            ->leftJoin('shipment_orders as so', 'so.id', '=', 'o.shipment_order_id')
            ->whereIn('o.status', [self::STATUS_DRAFT, self::STATUS_PENDING])
            ->whereNull('so.cancelled_at');
    }

    public static function marketplaces(): array
    {
        return ['Shopee', 'Tokopedia', 'TikTok Shop', 'Lazada', 'Blibli', 'Bukalapak'];
    }

    /**
     * Nomor dokumen berikutnya, contoh: OUT-202608-0007.
     */
    protected static function codePrefix(): string
    {
        return 'OUT-'.now()->format('Ym').'-';
    }

    protected function postedLabel(): string
    {
        return 'Terkirim';
    }
}
