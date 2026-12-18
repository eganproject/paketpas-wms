<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Modul Prediksi Restock & Stok Mati (stock_forecast): hanya izin baru, tanpa
 * tabel. Angkanya dihitung dari stock_movements, warehouse_stocks, dokumen
 * barang keluar terbuka, dan PO/produksi terbuka. Setelan di app_settings.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'stock-forecast.view' => 'Melihat prediksi stok habis, saran pesan ulang, dan stok mati',
        'stock-forecast.export' => 'Mengunduh Excel prediksi stok dan stok mati',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => 'Prediksi Restock & Stok Mati', 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id', 'slug');

        foreach (DB::table('roles')->get(['id', 'slug', 'is_super_admin']) as $role) {
            $grant = match (true) {
                (bool) $role->is_super_admin, $role->slug === 'admin' => $ids->values(),
                $role->slug === 'staff-gudang' => $ids->only('stock-forecast.view')->values(),
                default => collect(),
            };

            foreach ($grant as $permissionId) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
