<?php

namespace App\Access;

use App\Models\User;
use App\Modules\ModuleRegistry;

/**
 * Izin per data sensitif ("fields.<kode>"): siapa boleh melihat HPP, laba,
 * harga jual, kontak pembeli, gaji, dan seterusnya.
 *
 * Satu sumber untuk semua jalur keluar data:
 *  - JSON tampilan Next.js (App\Support\Frontend\ViewDataSerializer);
 *  - Excel (App\Services\TableExport, kolom bertanda grup);
 *  - PDF dan API lain: allows() / strip().
 */
class FieldAccess
{
    public static function permission(string $group): string
    {
        return 'fields.'.$group;
    }

    public static function allows(?User $user, string $group): bool
    {
        return $user !== null && $user->can(self::permission($group));
    }

    /**
     * HPP, batas bawah, dan margin di halaman harga/laba: margin membuka HPP,
     * jadi keduanya dibutuhkan.
     */
    public static function allowsCostAndProfit(?User $user): bool
    {
        return self::allows($user, 'cost') && self::allows($user, 'profit');
    }

    /** @return array<string, FieldGroup> */
    public static function groups(): array
    {
        return app(ModuleRegistry::class)->fieldGroups();
    }

    /**
     * Kunci (huruf kecil) yang tidak boleh dilihat pengguna ini, beserta
     * grupnya. Kunci yang terdaftar di beberapa grup butuh semua izinnya.
     *
     * @return array<string, string> kunci => kode grup
     */
    public static function hiddenKeys(?User $user): array
    {
        $hidden = [];

        foreach (self::groups() as $code => $group) {
            if (self::allows($user, $code)) {
                continue;
            }
            foreach ($group->keys as $key) {
                $hidden[$key] ??= $code;
            }
        }

        return $hidden;
    }

    /**
     * Buang kunci sensitif dari array (di semua tingkat).
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function strip(?User $user, array $data): array
    {
        $hidden = self::hiddenKeys($user);

        return $hidden === [] ? $data : self::stripKeys($data, $hidden);
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $hidden
     * @return array<mixed>
     */
    private static function stripKeys(array $data, array $hidden): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && isset($hidden[strtolower($key)])) {
                unset($data[$key]);

                continue;
            }
            if (is_array($value)) {
                $data[$key] = self::stripKeys($value, $hidden);
            }
        }

        return $data;
    }
}
