<?php

namespace App\Models;

use App\Billing\ModuleAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu klien Paketpas. Tabel ini sendiri global (tidak dibatasi tenant).
 */
class Tenant extends Model
{
    protected $fillable = ['name', 'slug', 'is_active'];

    protected $hidden = ['stock_api_token_hash'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'module_overrides' => 'array'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Setelan manual admin platform per modul: true = selalu aktif,
     * false = selalu mati. Modul yang tidak ada di sini ikut paket.
     *
     * @return array<string, bool>
     */
    public function moduleOverrides(): array
    {
        $overrides = [];

        foreach ((array) ($this->module_overrides ?? []) as $module => $enabled) {
            if (in_array($module, ModuleAccess::codes(), true) && is_bool($enabled)) {
                $overrides[$module] = $enabled;
            }
        }

        return $overrides;
    }

    public function setModuleOverride(string $module, string $mode): void
    {
        $overrides = $this->moduleOverrides();

        match ($mode) {
            ModuleAccess::OVERRIDE_ON => $overrides[$module] = true,
            ModuleAccess::OVERRIDE_OFF => $overrides[$module] = false,
            default => null,
        };

        if ($mode === ModuleAccess::OVERRIDE_PLAN) {
            unset($overrides[$module]);
        }

        $this->module_overrides = $overrides === [] ? null : $overrides;
    }

    public static function findByStockApiToken(?string $token): ?self
    {
        if ($token === null || $token === '') {
            return null;
        }

        return static::query()
            ->where('stock_api_token_hash', hash('sha256', $token))
            ->where('is_active', true)
            ->first();
    }

    /**
     * Nilai turunan untuk tampilan Next.js. Hash token API tidak pernah
     * dikirim; yang dikirim hanya penanda sudah ada atau belum.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'stock_api_token_exists' => array_key_exists('stock_api_token_hash', $attributes)
                ? filled($attributes['stock_api_token_hash'])
                : null,
        ];
    }
}
