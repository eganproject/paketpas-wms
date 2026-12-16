<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hak akses modul Penggajian dan izin data sensitif fields.salary.
 * Diberikan ke peran Super Admin dan Admin.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> */
    protected array $permissions = [
        'payroll.view' => ['Melihat proses gaji, slip, dan profil gaji karyawan', 'Penggajian'],
        'payroll.manage' => ['Membuat dan menghitung gaji (draft), mengubah profil gaji karyawan', 'Penggajian'],
        'payroll.approve' => ['Menyetujui, membuka kembali, dan menandai gaji dibayar', 'Penggajian'],
        'payroll.settings' => ['Mengatur komponen gaji, BPJS, PPh 21, dan tabel pajak', 'Penggajian'],
        'fields.salary' => ['Melihat gaji pokok, tunjangan, potongan, iuran BPJS, PPh 21 & gaji bersih', 'Data Sensitif'],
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
