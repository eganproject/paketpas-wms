<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Izin Pengaturan Modul dan izin per data sensitif (fields.*).
 *
 * Supaya tidak ada yang tiba-tiba kehilangan akses setelah pembaruan, izin
 * baru diberikan ke peran yang selama ini sudah bisa melihat data itu:
 *  - prices.view_cost diganti nama menjadi fields.profit (laba, margin,
 *    potongan & dana cair marketplace), pemegangnya tetap sama;
 *  - fields.cost (HPP): pemegang prices.view_cost atau owner-reports.view
 *    (form barang dulu hanya menampilkan HPP untuk owner-reports.view;
 *    products.update sengaja tidak, supaya staf gudang tidak melihat HPP);
 *  - fields.profit juga untuk owner-reports.view (Ringkasan Bisnis dulu
 *    selalu menampilkan laba ke pembukanya);
 *  - fields.selling_price (harga jual & nilai penjualan): semua peran,
 *    karena sebelumnya harga jual tidak dibatasi;
 *  - settings.view / settings.update: peran yang boleh mengubah pengaturan
 *    lama (pesanan, barang rusak, absensi), yaitu admin dan super admin.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> */
    private array $permissions = [
        'settings.view' => ['Melihat Pengaturan Modul', 'Pengaturan Modul'],
        'settings.update' => ['Mengubah Pengaturan Modul', 'Pengaturan Modul'],
        'fields.cost' => ['Melihat HPP / harga modal barang', 'Data Sensitif'],
        'fields.profit' => ['Melihat laba, margin, potongan & dana cair marketplace', 'Data Sensitif'],
        'fields.selling_price' => ['Melihat harga jual & nilai penjualan', 'Data Sensitif'],
    ];

    public function up(): void
    {
        $now = now();

        $oldCost = DB::table('permissions')->where('slug', 'prices.view_cost')->value('id');
        $newProfit = DB::table('permissions')->where('slug', 'fields.profit')->value('id');

        if ($oldCost !== null && $newProfit === null) {
            DB::table('permissions')->where('id', $oldCost)->update(['slug' => 'fields.profit']);
        }

        foreach ($this->permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $holders = fn (array $slugs) => DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->whereIn('permissions.slug', $slugs)
            ->pluck('permission_role.role_id')
            ->all();

        $superAdmins = DB::table('roles')->where('is_super_admin', true)->pluck('id')->all();
        $admins = DB::table('roles')->where('slug', 'admin')->pluck('id')->all();
        $allRoles = DB::table('roles')->pluck('id')->all();

        $this->grant('fields.cost', array_merge($superAdmins, $holders(['fields.profit', 'owner-reports.view'])));
        $this->grant('fields.profit', array_merge($superAdmins, $holders(['owner-reports.view'])));
        $this->grant('fields.selling_price', $allRoles);
        $this->grant('settings.view', array_merge($superAdmins, $admins));
        $this->grant('settings.update', array_merge($superAdmins, $admins));
    }

    public function down(): void
    {
        $slugs = ['settings.view', 'settings.update', 'fields.cost', 'fields.selling_price'];
        $ids = DB::table('permissions')->whereIn('slug', $slugs)->pluck('id');

        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        DB::table('permissions')->where('slug', 'fields.profit')
            ->update(['slug' => 'prices.view_cost', 'group' => 'Harga Marketplace']);
    }

    /** @param  array<int, int>  $roleIds */
    private function grant(string $slug, array $roleIds): void
    {
        $permissionId = DB::table('permissions')->where('slug', $slug)->value('id');

        foreach (array_unique($roleIds) as $roleId) {
            DB::table('permission_role')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
};
