<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu lokasi rak (bin) di dalam gudang, mis. A-01-02.
 *
 * Kode unik per gudang. Lokasi yang masih berisi barang tidak bisa dihapus,
 * hanya dinonaktifkan; lokasi nonaktif tidak bisa dipilih sebagai tujuan.
 * Lihat docs/LOKASI-RAK.md.
 */
class WarehouseLocation extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const TYPE_STORAGE = 'storage';

    public const TYPE_PICKING = 'picking';

    public const TYPE_STAGING = 'staging';

    public const TYPE_QUARANTINE = 'quarantine';

    public const TYPES = [
        self::TYPE_STORAGE => 'Rak simpan',
        self::TYPE_PICKING => 'Rak ambil (picking)',
        self::TYPE_STAGING => 'Area transit',
        self::TYPE_QUARANTINE => 'Area karantina',
    ];

    protected $fillable = ['warehouse_id', 'code', 'zone', 'name', 'type', 'pick_sequence', 'is_active', 'max_cbm', 'max_weight_kg'];

    protected $attributes = [
        'type' => self::TYPE_STORAGE,
        'pick_sequence' => 0,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'pick_sequence' => 'integer',
            'max_cbm' => 'float',
            'max_weight_kg' => 'float',
        ];
    }

    /**
     * Kode lokasi aktif untuk saran isian "Lokasi Rak" di master barang.
     * Kosong bila modul Lokasi Rak mati.
     *
     * @return list<string>
     */
    public static function codeSuggestions(): array
    {
        if (! app(\App\Locations\LocationLedger::class)->enabled()) {
            return [];
        }

        return static::query()->where('is_active', true)
            ->orderBy('code')->limit(2000)->distinct()->pluck('code')->all();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(LocationStock::class, 'location_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Urutan jalur ambil: urutan jalur dulu, lalu kode. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('pick_sequence')->orderBy('code')->orderBy('id');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")
                ->orWhereLike('zone', "%{$term}%")
                ->orWhereLike('name', "%{$term}%");
        }));
    }

    /** Kode baku: huruf besar, tanpa spasi di tepi, spasi ganda dirapikan. */
    public static function normalizeCode(?string $code): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', mb_strtoupper(trim((string) $code))) ?? '', 0, 50);
    }

    /**
     * Lokasi aktif untuk pilihan di form: [{id, code, zone, warehouse_id}].
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function options(?int $warehouseId = null): \Illuminate\Support\Collection
    {
        return static::query()
            ->active()
            ->when($warehouseId, fn (Builder $q) => $q->where('warehouse_id', $warehouseId))
            ->ordered()
            ->get(['id', 'warehouse_id', 'code', 'zone', 'name', 'type']);
    }

    public function typeLabel(): string
    {
        // Relasi yang dimuat sebagian (mis. items.location:id,code di Barang
        // Masuk) tidak membawa kolom type.
        $type = (string) ($this->attributes['type'] ?? '');

        return self::TYPES[$type] ?? $type;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['type_label' => $this->typeLabel()];
    }
}
