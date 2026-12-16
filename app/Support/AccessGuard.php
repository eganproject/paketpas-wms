<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;

/**
 * Penjaga agar hak akses tidak bisa dinaikkan sendiri.
 *
 * Role "admin" sengaja tidak diberi izin menghapus pengguna atau mengatur
 * matriks hak akses. Tanpa penjagaan ini batas itu hanya hiasan: pemegang
 * izin mengubah pengguna cukup memindahkan dirinya ke role super admin, dan
 * pemegang izin mengubah role cukup mencentang izin yang tidak ia punya pada
 * role-nya sendiri.
 *
 * Aturannya satu: selain super admin, seseorang hanya bisa memberikan apa
 * yang ia sendiri miliki. Super admin tidak tersentuh.
 */
class AccessGuard
{
    /**
     * Izin yang akan ditambahkan pada role tetapi tidak dimiliki pengubahnya.
     *
     * Izin yang memang sudah ada pada role tidak dihitung, supaya mengubah
     * nama role yang izinnya lebih luas tidak ikut ditolak.
     *
     * @param  array<int, int|string>  $permissionIds
     * @return array<int, int>
     */
    public static function unheldPermissions(User $actor, array $permissionIds, ?Role $role = null): array
    {
        if ($actor->isSuperAdmin()) {
            return [];
        }

        $allowed = array_merge(
            self::heldPermissionIds($actor),
            $role?->permissions()->pluck('permissions.id')->all() ?? [],
        );

        return array_values(array_diff(array_map('intval', $permissionIds), $allowed));
    }

    /**
     * Izin tambahan/pencabutan per pengguna yang hendak diubah tetapi izinnya
     * tidak dimiliki pengubah. Mencabut izin yang tidak ia punya juga
     * ditolak, supaya ia tidak mengatur hal yang tidak ia kuasai. Pengecualian
     * yang sudah ada pada target dan tidak diubah tidak dihitung.
     *
     * @param  array<int, int|string>  $permissionIds  izin yang ditambah atau dicabut
     * @param  array<int, int>  $unchanged  izin yang pengecualiannya tidak berubah
     * @return array<int, int>
     */
    public static function unheldOverrides(User $actor, array $permissionIds, array $unchanged = []): array
    {
        if ($actor->isSuperAdmin()) {
            return [];
        }

        return array_values(array_diff(
            array_map('intval', $permissionIds),
            self::heldPermissionIds($actor),
            array_map('intval', $unchanged),
        ));
    }

    /** @return array<int, int> */
    public static function heldPermissionIds(User $actor): array
    {
        $slugs = $actor->effectivePermissionSlugs();

        return \App\Models\Permission::query()->whereIn('slug', $slugs)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Hanya super admin yang boleh menyentuh akun atau role super admin.
     * Akun admin platform hanya boleh diubah admin platform: kalau tidak,
     * Super Admin sebuah tenant bisa mengganti sandinya lalu masuk sebagai
     * admin platform dan melihat semua klien.
     */
    public static function mayManage(User $actor, User $target): bool
    {
        if ($target->isPlatformAdmin() && ! $actor->isPlatformAdmin()) {
            return false;
        }

        return $actor->isSuperAdmin() || ! $target->isSuperAdmin();
    }

    /**
     * Apakah target adalah satu-satunya super admin yang masih aktif.
     * Tanpa dia, tidak ada lagi yang bisa mengatur hak akses.
     */
    public static function isLastActiveSuperAdmin(User $target): bool
    {
        if (! $target->isSuperAdmin() || ! $target->is_active) {
            return false;
        }

        return ! User::query()
            ->whereKeyNot($target->getKey())
            ->where('is_active', true)
            ->whereHas('role', fn ($role) => $role->where('is_super_admin', true))
            ->exists();
    }
}
