<?php

namespace App\Modules;

use App\Billing\ModuleAccess;
use App\Models\AppSetting;
use App\Models\ModuleSettingChange;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Membaca dan menulis setelan modul milik tenant aktif.
 *
 *  - get('orders.normal_ship_days') -> nilai bertipe (bawaan bila kosong).
 *  - put([...], $user) -> validasi, simpan, catat riwayat perubahan.
 *
 * Setelan yang `requires` setelan boolean lain mengembalikan nilai bawaannya
 * selama induknya mati, supaya modul tidak membaca tarif dari fitur yang
 * sedang dimatikan klien.
 */
class ModuleSettings
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleAccess $modules,
    ) {}

    public function get(string $key): mixed
    {
        $setting = $this->registry->setting($key)
            ?? throw new InvalidArgumentException("Setelan {$key} tidak terdaftar di app/Modules/Definitions.");

        if (($parent = $setting->requiresKey()) !== null && $this->get($parent) !== true) {
            return $setting->defaultValue();
        }

        return $setting->cast(AppSetting::get($key));
    }

    /**
     * Semua nilai setelan satu modul (tanpa memperhitungkan requires), untuk form.
     *
     * @return array<string, mixed>
     */
    public function values(ModuleDefinition $definition): array
    {
        $values = [];

        foreach ($definition->settings() as $setting) {
            $values[$setting->key] = $setting->cast(AppSetting::get($setting->key));
        }

        return $values;
    }

    /** Modul ini terbuka untuk tenant (paket/saklar pemilik SaaS). */
    public function available(ModuleDefinition $definition, ?int $tenantId = null): bool
    {
        $billing = $definition->billingModule();

        return $billing === null
            || $this->modules->enabled($tenantId ?? TenantContext::current()->id(), $billing);
    }

    /**
     * Modul yang boleh dilihat pengguna ini di halaman Pengaturan Modul.
     *
     * @return array<string, ModuleDefinition>
     */
    public function visibleTo(User $user): array
    {
        return array_filter(
            $this->registry->all(),
            fn (ModuleDefinition $definition) => $definition->settings() !== []
                && $this->available($definition, $user->tenant_id)
                && $user->can($definition->viewAbility()),
        );
    }

    /**
     * Simpan setelan satu modul. Kunci yang tidak dikirim tidak diubah.
     *
     * @param  array<string, mixed>  $input  kunci lengkap => nilai
     * @return list<string> kunci yang benar-benar berubah
     *
     * @throws ValidationException
     */
    public function put(ModuleDefinition $definition, array $input, ?User $actor = null): array
    {
        $settings = collect($definition->settings())->keyBy('key');
        $unknown = array_diff(array_keys($input), $settings->keys()->all());

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'settings' => 'Setelan tidak dikenal untuk modul ini: '.implode(', ', $unknown).'.',
            ]);
        }

        $rules = [];
        $attributes = [];
        foreach ($input as $key => $value) {
            $rules[$this->field($key)] = $settings[$key]->rules();
            $attributes[$this->field($key)] = $settings[$key]->label;
        }

        $data = validator(
            collect($input)->mapWithKeys(fn ($value, $key) => [$this->field($key) => $value])->all(),
            $rules,
            [],
            $attributes,
        )->validate();

        $changed = [];

        DB::transaction(function () use ($data, $settings, $actor, &$changed) {
            foreach ($data as $field => $value) {
                $key = $this->key($field);
                /** @var Setting $setting */
                $setting = $settings[$key];
                $new = $value === null ? null : $setting->serialize($value);
                $old = AppSetting::query()->whereKey($key)->value('value');

                // Nilai lama yang belum pernah disimpan = nilai bawaan.
                $oldEffective = $old ?? $setting->serialize($setting->defaultValue());
                $newEffective = $new ?? $setting->serialize($setting->defaultValue());

                if ($oldEffective === $newEffective) {
                    continue;
                }

                AppSetting::put($key, $new);
                ModuleSettingChange::create([
                    'module' => $this->registry->ownerOf($key)?->key() ?? strtok($key, '.'),
                    'key' => $key,
                    'old_value' => $oldEffective,
                    'new_value' => $newEffective,
                    'user_id' => $actor?->getKey(),
                    'ip_address' => request()?->ip(),
                ]);
                $changed[] = $key;
            }
        });

        if ($changed !== []) {
            $definition->saved($changed);
        }

        return $changed;
    }

    /** Titik pada kunci bentrok dengan notasi titik validator Laravel. */
    private function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    private function key(string $field): string
    {
        return str_replace('__', '.', $field);
    }
}
