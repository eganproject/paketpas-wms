<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hak akses HRIS: jadwal shift, koreksi absen, lembur, saldo & jenis cuti,
 * persetujuan pengajuan karyawan, reimbursement, dan kasbon.
 * Diberikan ke peran Super Admin dan Admin.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> */
    protected array $permissions = [
        'schedules.view' => ['Melihat jadwal shift karyawan', 'Absensi'],
        'schedules.update' => ['Mengatur jadwal shift, pola shift, dan menyetujui tukar shift', 'Absensi'],
        'corrections.view' => ['Melihat koreksi absen', 'Absensi'],
        'corrections.create' => ['Mencatat koreksi absen atas nama karyawan', 'Absensi'],
        'overtimes.view' => ['Melihat lembur karyawan', 'Absensi'],
        'overtimes.create' => ['Mencatat lembur atas nama karyawan', 'Absensi'],
        'leaves.balances' => ['Melihat dan menyesuaikan saldo cuti', 'Absensi'],
        'leaves.types' => ['Mengatur jenis cuti & izin', 'Absensi'],
        'hr-requests.view' => ['Melihat semua pengajuan karyawan', 'Absensi'],
        'hr-requests.approve' => ['Menyetujui pengajuan karyawan di tingkat HR', 'Absensi'],
        'reimbursements.view' => ['Melihat reimbursement karyawan', 'Reimbursement & Kasbon'],
        'reimbursements.manage' => ['Mencatat reimbursement, mengatur jenisnya, dan menandai dibayar', 'Reimbursement & Kasbon'],
        'loans.view' => ['Melihat kasbon & pinjaman karyawan', 'Reimbursement & Kasbon'],
        'loans.manage' => ['Mencatat kasbon & pinjaman dan pembayaran cicilannya', 'Reimbursement & Kasbon'],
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
