<?php

namespace App\Models;

use App\Billing\ModuleAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Satu klien Paketpas. Tabel ini sendiri global (tidak dibatasi tenant).
 */
class Tenant extends Model
{
    protected $fillable = [
        'name', 'slug', 'is_active',
        'contact_name', 'contact_phone', 'contact_email', 'business_type', 'city', 'address', 'notes',
        'contract_started_on', 'contract_months',
    ];

    /** Profil & kontak klien, diubah admin platform di halaman detail klien. */
    public const PROFILE_FIELDS = [
        'contact_name', 'contact_phone', 'contact_email', 'business_type', 'city', 'address', 'notes',
        'contract_started_on', 'contract_months',
    ];

    protected $hidden = ['stock_api_token_hash'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'module_overrides' => 'array',
            'contract_started_on' => 'date',
            'contract_months' => 'integer',
        ];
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

    /** Lama kontrak minimal: angka klien, atau bawaan config. */
    public function contractMonths(): int
    {
        return max(1, (int) ($this->contract_months ?? config('billing.min_contract_months', 6)));
    }

    /** Hari pertama setelah kontrak minimal selesai, atau null bila belum mulai. */
    public function contractEndsOn(): ?Carbon
    {
        return $this->contract_started_on?->copy()->startOfDay()->addMonthsNoOverflow($this->contractMonths());
    }

    /** Masih di dalam masa kontrak minimal (berhenti sebelum ini = melanggar kontrak). */
    public function inMinimumContract(?Carbon $at = null): bool
    {
        $end = $this->contractEndsOn();

        return $end !== null && ($at ?? now())->lt($end);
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
            'contract_months_effective' => $this->contractMonths(),
            'contract_ends_on' => $this->contractEndsOn()?->toDateString(),
            'in_minimum_contract' => $this->inMinimumContract(),
            'stock_api_token_exists' => array_key_exists('stock_api_token_hash', $attributes)
                ? filled($attributes['stock_api_token_hash'])
                : null,
        ];
    }
}
