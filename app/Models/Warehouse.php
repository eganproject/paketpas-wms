<?php

namespace App\Models;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Satu gudang milik klien.
 *
 * Tiap tenant selalu punya tepat satu gudang default. Dokumen yang dibuat
 * tanpa memilih gudang (penjualan lama, aplikasi HP versi lama, tes) memakai
 * gudang default, dan selisih saldo yang ditulis langsung ke products tanpa
 * lewat StockService juga dianggap milik gudang default (lihat
 * WarehouseStock::breakdown). Lihat docs/MULTI-GUDANG.md.
 */
class Warehouse extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['code', 'name', 'address', 'is_active'];

    protected $attributes = [
        'is_default' => false,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(WarehouseStock::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Urutan tampilan: default dulu, lalu nama. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('is_default')->orderBy('name')->orderBy('id');
    }

    /**
     * Gudang default tenant aktif; dibuat bila belum ada (tenant baru,
     * atau sesudah data dikosongkan).
     */
    public static function default(): self
    {
        $found = static::query()->where('is_default', true)->orderBy('id')->first();

        if ($found) {
            return $found;
        }

        return DB::transaction(function () {
            // Dua permintaan pertama yang bersamaan tidak boleh sama-sama membuat.
            TenantContext::current()->require();

            $existing = static::query()->lockForUpdate()->orderBy('id')->first();

            if ($existing) {
                $existing->forceFill(['is_default' => true, 'is_active' => true])->save();

                return $existing;
            }

            $warehouse = new static(['code' => 'UTAMA', 'name' => 'Gudang Utama']);
            $warehouse->forceFill(['is_default' => true])->save();

            return $warehouse;
        });
    }

    public static function defaultId(): int
    {
        return (int) static::default()->getKey();
    }

    /** Jadikan gudang ini default (satu-satunya). */
    public function makeDefault(): void
    {
        DB::transaction(function () {
            static::query()->whereKeyNot($this->getKey())->where('is_default', true)->update(['is_default' => false]);
            $this->forceFill(['is_default' => true, 'is_active' => true])->save();
        });
    }

    /**
     * Modul Multi Gudang terbuka untuk tenant aktif. Bila tertutup, semua
     * dokumen baru memakai gudang default dan pilihan gudang tidak tampil.
     */
    public static function moduleEnabled(): bool
    {
        return app(\App\Billing\ModuleAccess::class)
            ->enabled(TenantContext::current()->id(), \App\Billing\ModuleAccess::MULTI_WAREHOUSE);
    }

    /**
     * Gudang aktif untuk pilihan di form: [{id, code, name, is_default}].
     * Hanya gudang default bila modul Multi Gudang tertutup.
     *
     * @return Collection<int, self>
     */
    public static function options(): Collection
    {
        if (! static::moduleEnabled()) {
            return collect([static::default()]);
        }

        $columns = ['id', 'code', 'name', 'is_default', 'is_active'];
        $list = static::query()->active()->ordered()->get($columns);

        // Biasanya satu query; gudang default baru dibuat bila belum ada.
        if ($list->contains('is_default', true)) {
            return $list;
        }

        static::default();

        return static::query()->active()->ordered()->get($columns);
    }

    /** Lebih dari satu gudang aktif: tampilan perlu menampilkan pilihan gudang. */
    public static function isMulti(): bool
    {
        return static::moduleEnabled() && static::query()->active()->count() > 1;
    }

    /**
     * Aturan validasi kolom warehouse_id pada form dokumen: kosong = gudang
     * default, selain itu harus gudang aktif milik tenant ini.
     *
     * @return array<int, mixed>
     */
    public static function rule(bool $required = false): array
    {
        $exists = \App\Tenancy\TenantRule::exists('warehouses')->where('is_active', true);

        // Modul tertutup: hanya gudang default yang boleh dipilih.
        if (! static::moduleEnabled()) {
            $exists->where('is_default', true);
        }

        return [$required ? 'required' : 'nullable', 'integer', $exists];
    }

    public function label(): string
    {
        return $this->name;
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['label' => $this->label()];
    }
}
