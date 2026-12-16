<?php

namespace App\Models;

use App\Tenancy\TenantDB;
use App\Models\Concerns\FiltersByDate;
use App\Support\NormalizesScanCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * Satu pesanan gudang, dikenali dari nomor resinya. Berasal dari pesanan
 * toko yang ditarik lewat API (channelOrder) atau, untuk data lama, dari
 * berkas Import Resi (import). Lihat docs/FULFILLMENT.md.
 */
class ShipmentOrder extends Model
{
    use \App\Tenancy\BelongsToTenant;

    use FiltersByDate, NormalizesScanCode;

    protected $fillable = [
        'shipment_import_id',
        'tracking_number',
        'order_number',
        'marketplace',
        'store_name',
        'buyer_name',
        'order_status',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'courier',
        'shipping_method',
        'buyer_note',
        'order_date',
        'is_preorder',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_preorder' => 'boolean',
            'paid_at' => 'datetime',
            'computed_ship_by' => 'datetime',
            'po_days' => 'integer',
            'ship_by' => 'datetime',
            'ship_by_set_at' => 'datetime',
            'is_priority' => 'boolean',
            'shipped_at' => 'datetime',
        ];
    }

    /**
     * Perbarui shipped_at resi dari dokumen kirimnya.
     *
     * shipped_at hanya penyaring awal supaya resi yang sudah lama berangkat
     * bisa dilewati lewat indeks: tahapan resi tetap ditentukan dari dokumen
     * kirimnya. Dipanggil setiap kali dokumen kirim disimpan atau dihapus.
     * updated_at sengaja tidak disentuh.
     *
     * @param  iterable<int|null>  $ids
     */
    public static function syncShipped(iterable $ids): void
    {
        $ids = collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->values();

        foreach ($ids->chunk(500) as $chunk) {
            TenantDB::table('shipment_orders')->whereIn('id', $chunk->all())->update([
                'shipped_at' => TenantDB::table('outbounds')
                    ->selectRaw('MIN(outbounds.posted_at)')
                    ->whereColumn('outbounds.shipment_order_id', 'shipment_orders.id')
                    ->where('outbounds.status', Outbound::STATUS_POSTED),
            ]);
        }
    }

    /**
     * Penyaring awal "belum berangkat" lewat indeks. Selalu dipasangkan
     * dengan pemeriksaan dokumen kirim yang sebenarnya.
     */
    public function scopeNotYetShipped(Builder $query): Builder
    {
        return $query->whereNull('shipment_orders.shipped_at');
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(ShipmentImport::class, 'shipment_import_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShipmentOrderItem::class);
    }

    /** Pesanan toko asalnya, bila pesanan ini datang dari Shopee/TikTok lewat API. */
    public function channelOrder(): HasOne
    {
        return $this->hasOne(ChannelOrder::class);
    }

    public function outbounds(): HasMany
    {
        return $this->hasMany(Outbound::class);
    }

    /**
     * Dokumen gudang terakhir untuk resi ini — yang menentukan tahapannya.
     */
    public function outbound(): HasOne
    {
        return $this->hasOne(Outbound::class)->latestOfMany();
    }

    /** Dokumen penerimaan retur untuk resi ini. */
    public function returns(): HasMany
    {
        return $this->hasMany(ReturnReceipt::class);
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /* -------------------------------------------------------- pembatalan -- */

    /**
     * Kata yang menandakan pesanan batal pada status dari marketplace.
     *
     * Dicocokkan sebagai penggalan, bukan kata utuh, supaya "Dibatalkan",
     * "Cancelled", maupun "Pembatalan Diminta" sama-sama tertangkap. Permintaan
     * pembatalan yang belum disetujui sengaja ikut dihitung: justru saat itulah
     * paketnya belum boleh dipacking.
     *
     * @var array<int, string>
     */
    public const CANCELLED_MARKERS = ['batal', 'cancel'];

    public static function looksCancelled(?string $status): bool
    {
        if (blank($status)) {
            return false;
        }

        $needle = mb_strtolower($status);

        foreach (self::CANCELLED_MARKERS as $marker) {
            if (str_contains($needle, $marker)) {
                return true;
            }
        }

        return false;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Ditandai orang, bukan terbaca dari berkas import. */
    public function isCancelledByHand(): bool
    {
        return $this->isCancelled() && $this->cancelled_by !== null;
    }

    /**
     * Alasan resi ini tidak bisa lagi ditandai batal, atau null bila bisa.
     *
     * Paket yang sudah dikemas (Sudah QC) atau sudah diserahkan ke kurir
     * (Dikirim) hanya bisa dibatalkan pada hari yang sama dengan QC kemasnya.
     * Lewat dari hari itu paketnya dianggap sudah berangkat; pengembaliannya
     * dicatat lewat penerimaan retur.
     */
    public function cancellationBlocker(): ?string
    {
        // Resi yang sudah batal tetapi paketnya terlanjur dikirim tetap
        // tunduk pada aturan hari QC: tahapnya terbaca "dikirim" di bawah,
        // jadi stok paket yang berangkat kemarin tidak ikut dikembalikan.
        $stage = $this->stage();

        if (! in_array($stage, [self::STAGE_HANDOVER, self::STAGE_SHIPPED], true)) {
            return null;
        }

        $qc = $this->outbound->qcDate();

        if ($qc === null || $qc->isToday()) {
            return null;
        }

        return 'QC kemas '.$qc->translatedFormat('d M Y').', bukan hari ini. Batal hanya bisa pada hari yang sama dengan QC kemas'
            .($stage === self::STAGE_SHIPPED ? '; pengembalian barangnya dicatat lewat penerimaan retur.' : '.');
    }

    public function cancellationDetail(): string
    {
        if (! $this->isCancelled()) {
            return '';
        }

        return $this->isCancelledByHand()
            ? 'Ditandai batal · '.($this->cancellation_reason ?: 'tanpa alasan')
            : 'Batal menurut data import'.($this->order_status ? " ({$this->order_status})" : '');
    }

    /**
     * Keadaan turunan untuk tampilan baru (Next.js). Hanya dihitung dari
     * relasi yang sudah dimuat pemanggil, supaya daftar tidak menjadi N+1.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        // Baris agregat (mis. hitungan per ekspedisi) bukan satu resi.
        if (! array_key_exists('id', $this->attributes)) {
            return [];
        }

        $outboundKnown = $this->relationLoaded('outbound');
        $outbound = $outboundKnown ? $this->getRelation('outbound') : null;
        // Tahap membutuhkan jumlah unit dokumen: dari withSum atau baris yang dimuat.
        $stageKnown = $outboundKnown && (
            $outbound === null
            || $outbound->isPosted()
            || $this->isCancelled()
            || ! $outbound->isResiVerified()
            || (array_key_exists('items_sum_quantity', $outbound->getAttributes())
                && array_key_exists('items_sum_scanned_quantity', $outbound->getAttributes()))
        );
        $itemsKnown = $this->relationLoaded('items');
        $stage = $stageKnown && ($outbound !== null || $itemsKnown || $this->isCancelled()) ? $this->stage() : null;
        $deadline = $this->ship_by ? $this->deadlineState() : null;

        return [
            'stage' => $stage,
            'stage_label' => $stage ? self::STAGES[$stage] : null,
            'stage_detail' => $stage ? $this->stageDetail() : null,
            'is_cancelled' => $this->isCancelled(),
            'is_cancelled_by_hand' => $this->isCancelledByHand(),
            'cancellation_detail' => $this->cancellationDetail(),
            'cancellation_blocker' => $stage ? $this->cancellationBlocker() : null,
            'is_open' => $outboundKnown ? $this->isOpen() : null,
            'is_ship_by_locked' => $this->isShipByLocked(),
            'differs_from_tiktok' => $this->differsFromTikTok(),
            'deadline_state' => $deadline ? ['text' => $deadline[0], 'tone' => $deadline[1]] : null,
            'order_kind' => \App\Http\Controllers\Admin\OrderController::orderKind($this),
            'ready_label' => $stage ? \App\Http\Controllers\Admin\OrderController::readyLabel($this) : null,
            'total_quantity' => $itemsKnown ? $this->totalQuantity() : null,
            'unmatched_skus' => $itemsKnown ? $this->unmatchedItems()->pluck('sku')->values()->all() : null,
            'is_fully_matched' => $itemsKnown ? $this->isFullyMatched() : null,
        ];
    }

    /* ------------------------------------------------------------ tahap -- */

    public const STAGE_AWAITING_QC = 'belum-qc';

    public const STAGE_HANDOVER = 'serah-terima';

    /**
     * Nilai tahap lama ("siap") yang mungkin masih ada di bookmark atau tautan.
     * Tahap dihitung dari dokumen gudang, tidak pernah disimpan di database.
     */
    public const LEGACY_STAGES = ['siap' => self::STAGE_HANDOVER];

    public const STAGE_SHIPPED = 'dikirim';

    public const STAGE_CANCELLED = 'batal';

    /**
     * @var array<string, string>
     */
    public const STAGES = [
        self::STAGE_AWAITING_QC => 'Belum QC',
        self::STAGE_HANDOVER => 'Serah Terima',
        self::STAGE_SHIPPED => 'Dikirim',
        self::STAGE_CANCELLED => 'Dibatalkan',
    ];

    /**
     * Tahapan resi ini, dibaca dari dokumen gudangnya.
     *
     * QC berarti resi dan seluruh barangnya sudah discan. Selama belum, resi
     * tetap dianggap belum diperiksa — termasuk bila dokumennya sudah dibuat.
     */
    public function stage(): string
    {
        $outbound = $this->outbound;

        // Paket yang sudah berangkat tetap "dikirim" meskipun pesanannya
        // kemudian dibatalkan: stoknya memang sudah keluar, dan pembatalan
        // sesudah itu urusannya penerimaan retur, bukan halaman ini.
        if ($outbound?->isPosted()) {
            return self::STAGE_SHIPPED;
        }

        if ($this->isCancelled()) {
            return self::STAGE_CANCELLED;
        }

        if (! $outbound) {
            return self::STAGE_AWAITING_QC;
        }

        return $outbound->isResiVerified() && $this->outboundFullyScanned()
            ? self::STAGE_HANDOVER
            : self::STAGE_AWAITING_QC;
    }

    public function stageLabel(): string
    {
        return self::STAGES[$this->stage()];
    }

    /**
     * Kalimat pendek yang menjelaskan kenapa resi ada di tahap itu, dan apa
     * langkah berikutnya.
     */
    public function stageDetail(): string
    {
        $outbound = $this->outbound;

        if ($outbound?->isPosted()) {
            // Paket yang kembali disebut, supaya resi yang sudah diretur tidak
            // terbaca sebagai pengiriman yang tuntas. Hanya bila relasinya
            // dimuat pemanggil, agar daftar tidak menjadi N+1.
            $returned = $this->relationLoaded('returns')
                ? $this->returns->firstWhere('status', ReturnReceipt::STATUS_POSTED)
                : null;

            return 'Dikirim '.$outbound->posted_at?->translatedFormat('d M Y H:i')
                .($returned ? " · diretur ({$returned->code})" : '');
        }

        if ($this->isCancelled()) {
            // Dokumen yang sudah terlanjur dibuat perlu disebut: barangnya
            // mungkin sudah turun dari rak dan harus dikembalikan.
            if ($outbound?->wasReversed()) {
                return $this->cancellationDetail().' · batal setelah serah terima, stok sudah dikembalikan. Ambil paket dari kurir, kembalikan barang ke rak';
            }

            return $this->cancellationDetail()
                .($outbound ? " · kembalikan barang, hapus {$outbound->code}" : '');
        }

        if (! $outbound) {
            return $this->isFullyMatched()
                ? 'Belum discan sama sekali'
                : 'SKU belum lengkap di master barang';
        }

        if (! $outbound->isResiVerified()) {
            return 'Dokumen dibuat, resi belum discan';
        }

        if (! $this->outboundFullyScanned()) {
            return "Barang {$this->scannedUnits()}/{$this->orderedUnits()} unit discan";
        }

        // Ditolak penyetuju: antrean Serah Terima tidak memuatnya, jadi tanpa
        // keterangan ini paketnya tampak menunggu padahal tidak ada yang akan
        // memprosesnya.
        if ($outbound->isRejected()) {
            return 'QC selesai, ditolak penyetuju'
                .(filled($outbound->rejection_reason) ? ": {$outbound->rejection_reason}" : '')
                ." · buka {$outbound->code} untuk ajukan ulang atau hapus";
        }

        return $outbound->isPending()
            ? 'QC selesai, menunggu persetujuan'
            : 'QC selesai, menunggu diproses';
    }

    /**
     * Unit yang sudah discan pada dokumennya.
     */
    public function scannedUnits(): int
    {
        return $this->units('scanned_quantity');
    }

    public function orderedUnits(): int
    {
        return $this->units('quantity');
    }

    /**
     * Memakai hasil withSum bila pemanggilnya menyediakannya, supaya daftar
     * tidak memuat baris barang satu per satu.
     *
     * Bila tidak ada, dihitung langsung dari barisnya. Tanpa cadangan ini
     * angkanya jatuh menjadi nol dan tahapnya terbaca "Belum QC" — jawaban
     * yang salah tetapi terlihat wajar, sehingga tidak ada yang curiga.
     */
    protected function units(string $column): int
    {
        $outbound = $this->outbound;

        if (! $outbound) {
            return 0;
        }

        $summed = $outbound->getAttribute('items_sum_'.$column);

        return (int) ($summed ?? $outbound->items()->sum($column));
    }

    protected function outboundFullyScanned(): bool
    {
        return $this->orderedUnits() > 0 && $this->scannedUnits() >= $this->orderedUnits();
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    /**
     * Baris yang SKU-nya belum ada di master barang. Selama masih ada,
     * dokumen gudang tidak bisa dibuat otomatis dari pesanan ini.
     */
    public function unmatchedItems()
    {
        return $this->items->whereNull('product_id');
    }

    public function isFullyMatched(): bool
    {
        return $this->items->isNotEmpty() && $this->unmatchedItems()->isEmpty();
    }

    /**
     * Cari pesanan berdasarkan nomor resi, mengabaikan spasi dan besar kecil huruf.
     */
    public static function findByTrackingNumber(?string $code): ?self
    {
        if (blank($code)) {
            return null;
        }

        $trimmed = trim($code);

        // Resi biasanya discan apa adanya, jadi coba jalur ber-indeks dulu.
        $exact = static::with('items.product')->where('tracking_number', $trimmed)->first();

        if ($exact) {
            return $exact;
        }

        $needle = strtoupper(preg_replace('/\s+/', '', $trimmed));

        return static::with('items.product')
            ->whereRaw("UPPER(REPLACE(tracking_number, ' ', '')) = ?", [$needle])
            ->first();
    }

    /**
     * Saring resi menurut tahapannya.
     *
     * Perhitungannya dilakukan di database, bukan di PHP, supaya jumlah per
     * tahap tetap benar untuk seluruh data — bukan hanya halaman yang tampil.
     */
    public function scopeAtStage(Builder $query, ?string $stage): Builder
    {
        $stage = self::LEGACY_STAGES[$stage] ?? $stage;

        return match ($stage) {
            self::STAGE_SHIPPED => $query->shipped(),
            self::STAGE_HANDOVER => $query->qualityChecked(),
            self::STAGE_AWAITING_QC => $query->awaitingQc(),
            self::STAGE_CANCELLED => $query->cancelled(),
            default => $query,
        };
    }

    public function scopeShipped(Builder $query): Builder
    {
        return $query->whereHas('outbounds', fn (Builder $outbound) => $outbound
            ->where('status', Outbound::STATUS_POSTED));
    }

    /**
     * Dibatalkan dan memang belum berangkat.
     *
     * Yang sudah berangkat sengaja dikeluarkan dari sini supaya jumlah tiap
     * tahap tetap bisa dijumlahkan menjadi total tanpa ada yang terhitung dua
     * kali — persis seperti yang dilakukan stage().
     */
    public function scopeCancelled(Builder $query): Builder
    {
        return $query
            ->notYetShipped()
            ->whereNotNull('cancelled_at')
            ->whereDoesntHave('outbounds', fn (Builder $outbound) => $outbound
                ->where('status', Outbound::STATUS_POSTED));
    }

    /**
     * Sudah QC: resi terverifikasi dan seluruh barangnya discan, tetapi
     * dokumennya belum diproses.
     */
    public function scopeQualityChecked(Builder $query): Builder
    {
        return $query
            ->notYetShipped()
            ->whereNull('cancelled_at')
            ->whereDoesntHave('outbounds', fn (Builder $outbound) => $outbound
                ->where('status', Outbound::STATUS_POSTED))
            ->whereHas('outbounds', fn (Builder $outbound) => $outbound
                ->whereNotNull('resi_verified_at')
                ->whereHas('items')
                ->whereDoesntHave('items', fn (Builder $items) => $items
                    ->whereColumn('scanned_quantity', '<', 'quantity')));
    }

    /**
     * Belum QC: belum ada dokumennya, atau ada tetapi scannya belum tuntas.
     */
    public function scopeAwaitingQc(Builder $query): Builder
    {
        return $query
            ->notYetShipped()
            ->whereNull('cancelled_at')
            ->whereDoesntHave('outbounds', fn (Builder $outbound) => $outbound
                ->where('status', Outbound::STATUS_POSTED))
            ->where(fn (Builder $query) => $query
                ->whereDoesntHave('outbounds')
                ->orWhereHas('outbounds', fn (Builder $outbound) => $outbound
                    ->where(fn (Builder $outbound) => $outbound
                        ->whereNull('resi_verified_at')
                        ->orWhereDoesntHave('items')
                        ->orWhereHas('items', fn (Builder $items) => $items
                            ->whereColumn('scanned_quantity', '<', 'quantity')))));
    }

    /**
     * Tanggal yang dipakai menyaring dan mengurutkan resi: saat ia masuk ke
     * sistem, bukan saat pesanannya dibuat di marketplace.
     *
     * Keduanya sering berbeda hari — berkas TikTok lazim diunduh dan diunggah
     * sehari setelah pesanannya masuk. Bagi gudang yang berarti "hari ini"
     * adalah batch yang barusan diunggah, dan menyaring menurut tanggal
     * pesanan justru menyembunyikan persis pekerjaan yang sedang menunggu.
     *
     * Tanggal pesanan tetap tersimpan dan tetap ditampilkan di daftarnya; ia
     * hanya tidak lagi menjadi dasar saringan.
     *
     * Mengunggah ulang berkas yang sama tidak menggeser tanggal ini: resinya
     * sudah pernah masuk, dan pengunggahan kedua bukan pekerjaan baru.
     */
    /**
     * Pilihan saringan (marketplace, toko, kurir) dari seluruh data resi.
     *
     * Membacanya berarti memindai seluruh tabel resi, dan hasilnya hanya
     * berubah saat ada import — jadi disimpan sebentar di cache dan dibuang
     * setiap kali import masuk atau dihapus.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public static function filterOptions(string $column)
    {
        return collect(\Illuminate\Support\Facades\Cache::remember(
            \App\Tenancy\TenantContext::current()->cacheKey("shipment-orders.filter-options.{$column}"),
            now()->addMinutes(30),
            fn () => static::query()
                ->whereNotNull($column)->where($column, '!=', '')
                ->distinct()->orderBy($column)->pluck($column)->all(),
        ));
    }

    public static function forgetFilterOptions(): void
    {
        foreach (['marketplace', 'store_name', 'courier'] as $column) {
            \Illuminate\Support\Facades\Cache::forget(\App\Tenancy\TenantContext::current()->cacheKey("shipment-orders.filter-options.{$column}"));
        }
    }

    public function scopeDateBetween(Builder $query, \App\Support\DateRange $range): Builder
    {
        return \App\Support\DateRange::constrain($query, 'shipment_orders.created_at', $range->from, $range->to);
    }

    /* ------------------------------------------------------ resi kembar -- */

    /**
     * Resi yang berbagi nomor pesanan dengan resi lain.
     *
     * Satu pesanan seharusnya berangkat dengan satu resi. Kalau nomor pesanan
     * yang sama muncul dengan dua nomor resi, berarti resinya pernah dicetak
     * ulang atau diganti pihak marketplace — dan resi yang lama tetap tinggal
     * di sistem sebagai pekerjaan yang menunggu. Selama tidak ada yang
     * menyadarinya, pesanan itu berisiko dipacking dan dikirim dua kali.
     *
     * Kembarnya dicari atas seluruh data, bukan atas rentang tanggal yang
     * sedang dipilih. Resi pengganti hampir selalu masuk pada hari yang
     * berbeda dengan resi aslinya; membatasi pencarian pada satu hari justru
     * menyembunyikan persis pasangan yang ingin ditemukan, dan halaman akan
     * melapor "tidak ada duplikat" dengan penuh percaya diri.
     */
    public function scopeDuplicated(Builder $query): Builder
    {
        return $query
            ->whereNotNull('shipment_orders.order_number')
            ->where('shipment_orders.order_number', '!=', '')
            // Ada resi lain (nomor resi berbeda) dengan nomor pesanan yang
            // sama: dua baris dengan resi yang persis sama bukan kembaran.
            // Diperiksa per baris lewat indeks nomor pesanan, bukan dengan
            // mengelompokkan seluruh resi setiap kali halaman dibuka.
            ->whereExists(fn ($twin) => $twin->select(DB::raw(1))
                ->from('shipment_orders as kembar')
                ->whereColumn('kembar.tenant_id', 'shipment_orders.tenant_id')
                ->whereColumn('kembar.order_number', 'shipment_orders.order_number')
                ->whereColumn('kembar.tracking_number', '!=', 'shipment_orders.tracking_number'));
    }

    /**
     * Urutan khusus daftar resi kembar: pasangannya berdampingan.
     *
     * Kelompok yang anggotanya paling baru masuk berada di atas, sehingga
     * duplikat yang barusan tercipta langsung terlihat tanpa menyusuri halaman.
     * Tanpa pengelompokan ini kedua resi satu pesanan bisa terpisah sangat
     * jauh — yang lama berumur seminggu, yang baru hari ini — dan justru
     * perbandingan berdampinganlah yang membuat duplikatnya bisa dinilai.
     */
    public function scopeGroupedByOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw('(SELECT MAX(kembar.created_at) FROM shipment_orders AS kembar'
                .' WHERE kembar.order_number = shipment_orders.order_number) DESC')
            ->orderBy('shipment_orders.order_number')
            ->orderByDesc('shipment_orders.created_at')
            ->orderByDesc('shipment_orders.id');
    }

    /**
     * Resi lain yang berbagi nomor pesanan dengan sekumpulan resi.
     *
     * Dipakai daftar untuk menandai barisnya tanpa satu query per baris: satu
     * permintaan untuk seluruh halaman, berapa pun barisnya.
     *
     * @param  iterable<int, self>  $orders
     * @return array<string, array<int, string>>  nomor pesanan => nomor resinya
     */
    public static function twinsFor(iterable $orders): array
    {
        $numbers = collect($orders)
            ->pluck('order_number')
            ->filter(fn ($number) => filled($number))
            ->unique()
            ->values();

        if ($numbers->isEmpty()) {
            return [];
        }

        return static::query()
            ->whereIn('order_number', $numbers)
            ->orderBy('id')
            ->get(['id', 'order_number', 'tracking_number'])
            ->groupBy('order_number')
            ->filter(fn ($group) => $group->pluck('tracking_number')->unique()->count() > 1)
            ->map(fn ($group) => $group->pluck('tracking_number')->all())
            ->all();
    }

    /**
     * Terbaru lebih dulu, menurut tanggal yang sama dengan yang dipakai
     * saringannya — sampai ke jamnya, supaya dua unggahan pada hari yang sama
     * tetap berurutan.
     *
     * Sebelumnya daftar resi diurutkan menurut nomor barisnya. Menyaring
     * menurut satu tanggal lalu mengurutkan menurut hal lain membuat halaman
     * pertama tidak berisi yang paling baru.
     */
    public function scopeLatestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('shipment_orders.created_at')->orderByDesc('shipment_orders.id');
    }

    /* ------------------------------------------- batas kirim & stok ---- */

    /** Belum dikirim dan belum batal: masih harus dikerjakan gudang. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query
            ->notYetShipped()
            ->whereNull('shipment_orders.cancelled_at')
            ->whereDoesntHave('outbounds', fn (Builder $outbound) => $outbound
                ->where('status', Outbound::STATUS_POSTED));
    }

    /**
     * Belum diproses sama sekali: belum dikirim, belum batal, dan belum ada
     * yang discan di QC Kemas (resi maupun barangnya).
     */
    public function scopeNotStarted(Builder $query): Builder
    {
        return $query
            ->open()
            ->whereDoesntHave('outbounds', fn (Builder $outbound) => $outbound
                ->where(fn (Builder $outbound) => $outbound
                    ->whereNotNull('resi_verified_at')
                    ->orWhereHas('items', fn (Builder $items) => $items->where('scanned_quantity', '>', 0))));
    }

    /**
     * Saringan batas kirim di halaman Pesanan.
     */
    public function scopeDeadline(Builder $query, ?string $filter): Builder
    {
        $now = now();

        return match ($filter) {
            'overdue' => $query->open()->where('shipment_orders.ship_by', '<', $now),
            'today' => $query->open()->where('shipment_orders.ship_by', '<=', $now->copy()->endOfDay()),
            'tomorrow' => $query->open()->where('shipment_orders.ship_by', '<=', $now->copy()->addDay()->endOfDay()),
            'week' => $query->open()->where('shipment_orders.ship_by', '<=', $now->copy()->addDays(7)->endOfDay()),
            'missing' => $query->open()->whereNull('shipment_orders.ship_by'),
            'priority' => $query->open()->where('shipment_orders.is_priority', true),
            'mismatch' => $query->open()->differsFromTikTok(),
            default => $query,
        };
    }

    /**
     * Dikunci menurut TikTok padahal hitungan sistem lebih lambat (atau
     * belum ada): tanda setelan lama PO di sistem tidak sama dengan TikTok.
     */
    public function scopeDiffersFromTikTok(Builder $query): Builder
    {
        return $query
            ->where('shipment_orders.ship_by_source', \App\Services\OrderPlanner::SOURCE_TIKTOK)
            ->where(fn (Builder $query) => $query
                ->whereNull('shipment_orders.computed_ship_by')
                ->orWhereColumn('shipment_orders.computed_ship_by', '>', 'shipment_orders.ship_by'));
    }

    /**
     * Kesiapan stok resi Belum QC: siap dikemas, menunggu stok, atau SKU
     * tidak dikenal.
     */
    public function scopeStockStatus(Builder $query, ?string $status): Builder
    {
        if (! in_array($status, [\App\Services\OrderPlanner::READY, \App\Services\OrderPlanner::WAITING, \App\Services\OrderPlanner::UNKNOWN_SKU], true)) {
            return $query;
        }

        return $query->awaitingQc()->where('shipment_orders.stock_status', $status);
    }

    /**
     * Paling mendesak lebih dulu: prioritas, lalu batas kirim terdekat (yang
     * belum punya batas di akhir), lalu waktu bayar terlama.
     */
    public function scopeMostUrgentFirst(Builder $query): Builder
    {
        return $query
            ->orderByDesc('shipment_orders.is_priority')
            ->orderByRaw('CASE WHEN shipment_orders.ship_by IS NULL THEN 1 ELSE 0 END')
            ->orderBy('shipment_orders.ship_by')
            ->orderByRaw('COALESCE(shipment_orders.paid_at, shipment_orders.order_date, shipment_orders.created_at)')
            ->orderBy('shipment_orders.id');
    }

    public function isOpen(): bool
    {
        return ! $this->isCancelled() && ! $this->outbound?->isPosted();
    }

    public function isShipByLocked(): bool
    {
        return in_array($this->ship_by_source, \App\Services\OrderPlanner::LOCKED_SOURCES, true);
    }

    public function differsFromTikTok(): bool
    {
        return $this->ship_by_source === \App\Services\OrderPlanner::SOURCE_TIKTOK
            && ($this->computed_ship_by === null || ($this->ship_by && $this->computed_ship_by->gt($this->ship_by)));
    }

    /**
     * Sisa waktu sampai batas kirim, dalam kalimat pendek, dan nadanya.
     *
     * @return array{0: string, 1: string}|null [teks, warna]
     */
    public function deadlineState(): ?array
    {
        if (! $this->ship_by) {
            return null;
        }

        $now = now();

        if ($this->ship_by->lt($now)) {
            $days = (int) $this->ship_by->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());

            return [$days > 0 ? "Lewat {$days} hari" : 'Lewat batas', 'danger'];
        }

        if ($this->ship_by->isSameDay($now)) {
            return ['Hari ini', 'danger'];
        }

        $days = (int) $now->copy()->startOfDay()->diffInDays($this->ship_by->copy()->startOfDay());

        return $days === 1 ? ['Besok', 'warning'] : ["Sisa {$days} hari", $days <= 3 ? 'warning' : 'neutral'];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->whereLike('tracking_number', "%{$term}%")
                    ->orWhereLike('order_number', "%{$term}%")
                    ->orWhereLike('buyer_name', "%{$term}%")
                    ->orWhereLike('store_name', "%{$term}%")
                    ->orWhereHas('items', fn (Builder $items) => $items->whereLike('sku', "%{$term}%"));
            });
        });
    }
}
