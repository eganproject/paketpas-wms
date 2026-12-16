<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Izin modul Bahan Baku, Pembelian, Produksi, Akuntansi, dan laporan nilai
 * persediaan. Diberikan ke Super Admin dan Admin yang sudah ada (sama seperti
 * RolePermissionSeeder untuk tenant baru). Modul yang tertutup untuk klien
 * tetap menolak izin ini lewat ModuleAccess.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> */
    protected array $permissions = [
        'materials.view' => ['Melihat bahan baku, saldo, dan kartu stok bahan', 'Bahan Baku'],
        'materials.create' => ['Menambah bahan baku', 'Bahan Baku'],
        'materials.update' => ['Mengubah bahan baku', 'Bahan Baku'],
        'materials.delete' => ['Menghapus bahan baku yang belum dipakai', 'Bahan Baku'],
        'material-adjustments.view' => ['Melihat penyesuaian stok bahan', 'Bahan Baku'],
        'material-adjustments.create' => ['Membuat penyesuaian stok bahan (stok awal, opname, rusak)', 'Bahan Baku'],
        'purchase-orders.view' => ['Melihat PO dan penerimaan pembelian', 'Pembelian'],
        'purchase-orders.create' => ['Membuat dan mengubah PO draft', 'Pembelian'],
        'purchase-orders.update' => ['Mengirim, menutup, dan membatalkan PO', 'Pembelian'],
        'purchase-orders.receive' => ['Mencatat penerimaan barang dari PO', 'Pembelian'],
        'purchase-bills.view' => ['Melihat tagihan pemasok dan utang', 'Pembelian'],
        'purchase-bills.create' => ['Membuat dan membatalkan tagihan pemasok', 'Pembelian'],
        'purchase-bills.pay' => ['Mencatat pembayaran tagihan pemasok', 'Pembelian'],
        'boms.view' => ['Melihat resep produksi (BOM)', 'Produksi'],
        'boms.update' => ['Membuat dan mengubah resep produksi (BOM)', 'Produksi'],
        'production-orders.view' => ['Melihat perintah produksi', 'Produksi'],
        'production-orders.create' => ['Membuat dan mengubah perintah produksi draft', 'Produksi'],
        'production-orders.process' => ['Mengeluarkan bahan, menyelesaikan, dan membatalkan produksi', 'Produksi'],
        'accounts.view' => ['Melihat bagan akun', 'Akuntansi'],
        'accounts.update' => ['Menambah dan mengubah akun', 'Akuntansi'],
        'journals.view' => ['Melihat jurnal dan buku besar', 'Akuntansi'],
        'journals.create' => ['Membuat dan membatalkan jurnal umum', 'Akuntansi'],
        'financial-reports.view' => ['Melihat laba rugi, neraca, dan neraca saldo', 'Akuntansi'],
        'inventory-valuation.view' => ['Melihat nilai persediaan dan HPP per barang', 'Laporan'],
    ];

    public function up(): void
    {
        $now = now();

        foreach ($this->permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys($this->permissions))->pluck('id');
        $roleIds = DB::table('roles')->where(function ($query): void {
            $query->where('is_super_admin', true)->orWhere('slug', 'admin');
        })->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('permission_role')->updateOrInsert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_keys($this->permissions))->pluck('id');

        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
