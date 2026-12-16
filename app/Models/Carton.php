<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Satu koli fisik dengan kode unik yang dicetak sebagai QR.
 *
 * Koli dibuat saat penerimaan barang disetujui. Stok tetap dicatat dalam
 * satuan dasar (pcs) di products.stock; koli hanya identitas dan riwayat
 * perjalanan kardusnya, jadi membuka koli tidak mengubah stok.
 *
 * Riwayat ada di carton_events. Fitur lain (mis. transfer antar gudang)
 * menambah event lewat record() dan mencari koli dari hasil scan lewat
 * findByScan().
 */
class Carton extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const STATUS_SEALED = 'sealed';

    public const STATUS_OPENED = 'opened';

    public const EVENT_RECEIVED = 'received';

    public const EVENT_OPENED = 'opened';

    public const EVENT_RESEALED = 'resealed';

    public const EVENT_TRANSFERRED = 'transferred';

    /** Awalan kode koli, contoh KL-2612-000001. */
    public const CODE_PREFIX = 'KL-';

    protected $fillable = [
        'code',
        'product_id',
        'warehouse_id',
        'quantity',
        'inbound_id',
        'inbound_item_id',
        'sequence',
        'sequence_total',
        'status',
        'opened_at',
        'labels_printed_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'sequence' => 'integer',
            'sequence_total' => 'integer',
            'opened_at' => 'datetime',
            'labels_printed_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function inbound(): BelongsTo
    {
        return $this->belongsTo(Inbound::class);
    }

    public function inboundItem(): BelongsTo
    {
        return $this->belongsTo(InboundItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CartonEvent::class)->orderBy('id');
    }

    public function isSealed(): bool
    {
        return $this->status === self::STATUS_SEALED;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_SEALED => 'Utuh',
            self::STATUS_OPENED => 'Sudah dibuka',
            default => Str::headline((string) $this->status),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return [
            'status_label' => $this->statusLabel(),
            'is_sealed' => $this->isSealed(),
            'scan_url' => self::scanUrl($this->code),
        ];
    }

    /** Catat satu kejadian di riwayat koli. */
    public function record(string $type, ?Model $reference = null, ?string $note = null, array $meta = []): CartonEvent
    {
        return $this->events()->create([
            'type' => $type,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'user_id' => auth()->id(),
            'note' => $note,
            'meta' => $meta ?: null,
        ]);
    }

    /**
     * Isi QR koli: alamat yang bisa dibuka langsung dari kamera HP. Layar
     * scan di aplikasi juga menerima alamat ini (lihat normalizeScan).
     */
    public static function scanUrl(string $code): string
    {
        return url('/k/'.rawurlencode($code));
    }

    /**
     * Ambil kode koli dari hasil scan: kode saja, atau alamat dari QR.
     */
    public static function normalizeScan(string $scanned): string
    {
        $value = trim($scanned);

        if (preg_match('~/k/([^/?#\s]+)~i', $value, $match)) {
            $value = rawurldecode($match[1]);
        }

        return Str::upper(trim($value));
    }

    public static function findByScan(string $scanned): ?self
    {
        $code = self::normalizeScan($scanned);

        return $code === '' ? null : self::query()->where('code', $code)->first();
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $code = self::normalizeScan($term);

            $query->where(function (Builder $query) use ($term, $code) {
                $query->whereLike('code', "%{$code}%")
                    ->orWhereHas('product', fn (Builder $product) => $product
                        ->whereLike('sku', "%{$term}%")
                        ->orWhereLike('name', "%{$term}%"))
                    ->orWhereHas('inbound', fn (Builder $inbound) => $inbound->whereLike('code', "%{$term}%"));
            });
        });
    }

    /**
     * Buat koli untuk semua baris penerimaan yang diterima per koli.
     * Dipanggil di dalam transaksi posting penerimaan.
     *
     * @return Collection<int, Carton>
     */
    public static function createForInbound(Inbound $inbound): Collection
    {
        $inbound->loadMissing('items');

        $lines = $inbound->items->filter(fn (InboundItem $item) => $item->carton_quantity > 0 && $item->units_per_carton > 0);

        if ($lines->isEmpty()) {
            return collect();
        }

        $prefix = self::CODE_PREFIX.now()->format('ym').'-';
        $last = self::query()
            ->where('code', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByRaw('LENGTH(code) DESC')
            ->orderByDesc('code')
            ->value('code');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        $created = collect();

        foreach ($lines as $item) {
            for ($i = 1; $i <= $item->carton_quantity; $i++) {
                $carton = self::create([
                    'code' => $prefix.str_pad((string) $next++, 6, '0', STR_PAD_LEFT),
                    'product_id' => $item->product_id,
                    'warehouse_id' => $inbound->warehouseId(),
                    'quantity' => $item->units_per_carton,
                    'inbound_id' => $inbound->id,
                    'inbound_item_id' => $item->id,
                    'sequence' => $i,
                    'sequence_total' => $item->carton_quantity,
                    'status' => self::STATUS_SEALED,
                ]);

                $carton->record(self::EVENT_RECEIVED, $inbound, "Diterima lewat {$inbound->code}");
                $created->push($carton);
            }
        }

        return $created;
    }
}
