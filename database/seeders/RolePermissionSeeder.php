<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class RolePermissionSeeder extends Seeder
{
    /**
     * Every permission the application knows about, grouped by module.
     *
     * @var array<string, array<string, string>>
     */
    protected array $permissions = [
        'Dashboard' => [
            'dashboard.view' => 'Melihat dashboard',
        ],
        'Stok Barang' => [
            'products.view' => 'Melihat stok & data barang',
            'products.create' => 'Menambah barang',
            'products.update' => 'Mengubah barang',
            'products.delete' => 'Menghapus barang',
            'products.import' => 'Import barang & stok dari Excel',
        ],
        'Mutasi Stok' => [
            'movements.view' => 'Melihat mutasi stok',
            'movements.export' => 'Export mutasi stok ke Excel',
        ],
        'Laporan' => [
            'reports.view' => 'Melihat laporan stok & perputaran barang',
            'reports.export' => 'Export laporan stok ke Excel',
            'inventory-valuation.view' => 'Melihat nilai persediaan dan HPP per barang',
            'owner-reports.view' => 'Melihat Ringkasan Bisnis (omzet, laba, HPP, ketepatan kirim, retur, kinerja tim)',
        ],
        'Barang Rusak' => [
            'disposals.view' => 'Melihat stok & penanganan barang rusak',
            'disposals.create' => 'Membuat penanganan barang rusak',
            'disposals.delete' => 'Menghapus penanganan barang rusak',
            'disposals.post' => 'Mengajukan penanganan barang rusak',
            'disposals.approve' => 'Menyetujui penanganan barang rusak',
        ],
        'Stok Opname' => [
            'opnames.view' => 'Melihat stok opname',
            'opnames.create' => 'Membuka sesi stok opname',
            'opnames.update' => 'Mengisi hasil hitung opname',
            'opnames.delete' => 'Menghapus sesi stok opname',
            'opnames.post' => 'Mengajukan hasil stok opname',
            'opnames.approve' => 'Menyetujui stok opname',
            'opnames.export' => 'Export hasil stok opname ke Excel',
        ],
        'Penyesuaian Stok' => [
            'adjustments.view' => 'Melihat penyesuaian stok',
            'adjustments.create' => 'Membuat penyesuaian stok',
            'adjustments.update' => 'Mengubah penyesuaian stok',
            'adjustments.delete' => 'Menghapus penyesuaian stok',
            'adjustments.post' => 'Mengajukan penyesuaian stok',
            'adjustments.approve' => 'Menyetujui penyesuaian stok',
        ],
        'Gudang' => [
            'warehouses.view' => 'Melihat daftar gudang & stok per gudang',
            'warehouses.manage' => 'Menambah & mengubah gudang',
        ],
        'Pindah Stok' => [
            'transfers.view' => 'Melihat pindah stok antar gudang',
            'transfers.create' => 'Membuat & mengubah draf pindah stok',
            'transfers.post' => 'Memproses pindah stok (stok berpindah gudang)',
        ],
        'Lokasi Rak' => [
            'locations.view' => 'Melihat lokasi rak dan isinya',
            'locations.manage' => 'Menambah & mengubah lokasi rak, cetak label lokasi',
            'location-moves.view' => 'Melihat putaway & pindah lokasi',
            'location-moves.create' => 'Putaway & memindah barang antar lokasi rak',
        ],
        'Picking Gelombang' => [
            'pick-batches.view' => 'Melihat picking gelombang',
            'pick-batches.create' => 'Membuat & membatalkan gelombang',
            'pick-batches.pick' => 'Mengambil barang & menyortir ke pesanan (scan di HP)',
        ],
        'Batch & Kedaluwarsa' => [
            'lots.view' => 'Melihat batch & tanggal kedaluwarsa',
            'lots.manage' => 'Mengubah kode batch & tanggal kedaluwarsa, mengatur metode FIFO/LIFO/FEFO',
        ],
        'Pemasok' => [
            'suppliers.view' => 'Melihat daftar pemasok',
            'suppliers.create' => 'Menambah pemasok',
            'suppliers.update' => 'Mengubah pemasok',
            'suppliers.delete' => 'Menghapus pemasok',
        ],
        'Persetujuan' => [
            'approvals.view' => 'Melihat kotak masuk persetujuan',
        ],
        'Penerimaan Barang' => [
            'inbounds.view' => 'Melihat penerimaan barang',
            'inbounds.create' => 'Membuat penerimaan barang',
            'inbounds.update' => 'Mengubah penerimaan barang',
            'inbounds.delete' => 'Menghapus penerimaan barang',
            'inbounds.post' => 'Mengajukan & membatalkan penerimaan barang',
            'inbounds.approve' => 'Menyetujui penerimaan barang',
            'inbounds.export' => 'Export penerimaan barang & ringkasannya ke Excel',
        ],
        'Penjualan (Manual & Marketplace)' => [
            'outbounds.view' => 'Melihat penjualan manual & pengiriman pesanan',
            'outbounds.create' => 'Membuat penjualan manual',
            'outbounds.update' => 'Mengubah penjualan manual & pengiriman pesanan',
            'outbounds.delete' => 'Menghapus penjualan manual & pengiriman pesanan',
            'outbounds.scan' => 'Verifikasi scan resi & barang',
            'outbounds.post' => 'Mengajukan & membatalkan penjualan',
            'outbounds.approve' => 'Menyetujui penjualan',
        ],
        'Penerimaan Retur' => [
            'returns.view' => 'Melihat penerimaan retur',
            'returns.create' => 'Membuat penerimaan retur',
            'returns.update' => 'Mengubah penerimaan retur',
            'returns.delete' => 'Menghapus penerimaan retur',
            'returns.scan' => 'Verifikasi scan resi retur',
            'returns.post' => 'Mengajukan & membatalkan retur',
            'returns.approve' => 'Menyetujui penerimaan retur',
        ],
        'Pesanan Marketplace' => [
            'imports.view' => 'Melihat pesanan marketplace, packing list, dan laporan resi',
            'imports.create' => 'Mengurus pesanan: atur kirim, batas kirim, cocokkan SKU',
            'imports.cancel' => 'Menandai pesanan dibatalkan pembeli',
            'imports.sla_alerts' => 'Menerima email pengingat batas kirim pesanan',
        ],
        'Pengguna' => [
            'users.view' => 'Melihat daftar pengguna',
            'users.create' => 'Menambah pengguna',
            'users.update' => 'Mengubah pengguna',
            'users.delete' => 'Menghapus pengguna',
        ],
        'Role' => [
            'roles.view' => 'Melihat daftar role',
            'roles.create' => 'Menambah role',
            'roles.update' => 'Mengubah role',
            'roles.delete' => 'Menghapus role',
        ],
        'Hak Akses' => [
            'permissions.view' => 'Melihat hak akses',
            'permissions.update' => 'Mengatur hak akses role',
        ],
        'Marketplace' => [
            'channels.view' => 'Melihat toko marketplace, pemetaan SKU, retur toko & riwayat sinkron',
            'channels.connect' => 'Menghubungkan toko marketplace (Shopee, TikTok Shop)',
            'channels.update' => 'Mengatur toko marketplace (kirim stok, sinkron pesanan, aktif/nonaktif)',
            'channels.map' => 'Memetakan listing marketplace ke SKU internal',
        ],
        'Harga Marketplace' => [
            'prices.view' => 'Melihat harga jual per toko marketplace & pratinjau kirim harga',
            'prices.update' => 'Mengubah harga dasar, harga tetap toko, aturan harga & saklar kirim harga',
        ],
        'Pengaturan Modul' => [
            'settings.view' => 'Melihat Pengaturan Modul',
            'settings.update' => 'Mengubah Pengaturan Modul',
        ],
        // Izin per data sensitif: kolomnya disembunyikan di tampilan, JSON,
        // Excel, dan PDF bagi yang tidak berizin (App\Access\FieldAccess).
        'Data Sensitif' => [
            'fields.cost' => 'Melihat HPP / harga modal barang',
            'fields.profit' => 'Melihat laba, margin, potongan & dana cair marketplace',
            'fields.selling_price' => 'Melihat harga jual & nilai penjualan',
            'fields.salary' => 'Melihat gaji pokok, tunjangan, potongan, iuran BPJS, PPh 21 & gaji bersih',
        ],
        'Langganan' => [
            'billing.view' => 'Melihat paket, pemakaian & invoice langganan Paketpas',
            'billing.pay' => 'Mengirim konfirmasi pembayaran invoice langganan',
        ],
        'API Stok' => [
            'stock-api-access.view' => 'Melihat daftar IP API stok',
            'stock-api-access.update' => 'Menambah dan mengubah IP API stok',
            'stock-api-access.delete' => 'Menghapus IP API stok',
        ],
        'Absensi' => [
            'attendance.view' => 'Melihat absensi harian & rekap absensi',
            'leaves.view' => 'Melihat izin, sakit & cuti',
            'leaves.create' => 'Mencatat izin, sakit & cuti',
            'leaves.update' => 'Mengubah catatan izin, sakit & cuti',
            'leaves.delete' => 'Menghapus catatan izin, sakit & cuti',
            'attendance-settings.view' => 'Melihat lokasi & mesin absen',
            'attendance-settings.update' => 'Mengatur lokasi & mesin absen',
            'schedules.view' => 'Melihat jadwal shift karyawan',
            'schedules.update' => 'Mengatur jadwal shift, pola shift, dan menyetujui tukar shift',
            'corrections.view' => 'Melihat koreksi absen',
            'corrections.create' => 'Mencatat koreksi absen atas nama karyawan',
            'overtimes.view' => 'Melihat lembur karyawan',
            'overtimes.create' => 'Mencatat lembur atas nama karyawan',
            'leaves.balances' => 'Melihat dan menyesuaikan saldo cuti',
            'leaves.types' => 'Mengatur jenis cuti & izin',
            'hr-requests.view' => 'Melihat semua pengajuan karyawan',
            'hr-requests.approve' => 'Menyetujui pengajuan karyawan di tingkat HR',
        ],
        'Reimbursement & Kasbon' => [
            'reimbursements.view' => 'Melihat reimbursement karyawan',
            'reimbursements.manage' => 'Mencatat reimbursement, mengatur jenisnya, dan menandai dibayar',
            'loans.view' => 'Melihat kasbon & pinjaman karyawan',
            'loans.manage' => 'Mencatat kasbon & pinjaman dan pembayaran cicilannya',
        ],
        'Bahan Baku' => [
            'materials.view' => 'Melihat bahan baku, saldo, dan kartu stok bahan',
            'materials.create' => 'Menambah bahan baku',
            'materials.update' => 'Mengubah bahan baku',
            'materials.delete' => 'Menghapus bahan baku yang belum dipakai',
            'material-adjustments.view' => 'Melihat penyesuaian stok bahan',
            'material-adjustments.create' => 'Membuat penyesuaian stok bahan (stok awal, opname, rusak)',
        ],
        'Pembelian' => [
            'purchase-orders.view' => 'Melihat PO dan penerimaan pembelian',
            'purchase-orders.create' => 'Membuat dan mengubah PO draft',
            'purchase-orders.update' => 'Mengirim, menutup, dan membatalkan PO',
            'purchase-orders.receive' => 'Mencatat penerimaan barang dari PO',
            'purchase-bills.view' => 'Melihat tagihan pemasok dan utang',
            'purchase-bills.create' => 'Membuat dan membatalkan tagihan pemasok',
            'purchase-bills.pay' => 'Mencatat pembayaran tagihan pemasok',
        ],
        'Produksi' => [
            'boms.view' => 'Melihat resep produksi (BOM)',
            'boms.update' => 'Membuat dan mengubah resep produksi (BOM)',
            'production-orders.view' => 'Melihat perintah produksi',
            'production-orders.create' => 'Membuat dan mengubah perintah produksi draft',
            'production-orders.process' => 'Mengeluarkan bahan, menyelesaikan, dan membatalkan produksi',
        ],
        'Salin & Terbitkan Produk' => [
            'listing-studio.view' => 'Melihat salin produk marketplace dan lognya',
            'listing-studio.publish' => 'Menerbitkan & menyalin produk ke toko, atur pemetaan kategori',
        ],
        'Rekonsiliasi Dana' => [
            'settlements.view' => 'Melihat rekonsiliasi dana pencairan marketplace',
            'settlements.update' => 'Menandai selisih dana sudah diperiksa & menarik ulang pencairan',
        ],
        'Klaim Retur & Barang Hilang' => [
            'claims.view' => 'Melihat klaim retur & barang hilang beserta buktinya',
            'claims.create' => 'Membuat & mengubah klaim, mengunggah bukti',
            'claims.resolve' => 'Mencatat pengajuan, keputusan, dan dana klaim yang diterima',
        ],
        'Prediksi Restock & Stok Mati' => [
            'stock-forecast.view' => 'Melihat prediksi stok habis, saran pesan ulang, dan stok mati',
            'stock-forecast.export' => 'Mengunduh Excel prediksi stok dan stok mati',
        ],
        'Akuntansi' => [
            'accounts.view' => 'Melihat bagan akun',
            'accounts.update' => 'Menambah dan mengubah akun',
            'journals.view' => 'Melihat jurnal dan buku besar',
            'journals.create' => 'Membuat dan membatalkan jurnal umum',
            'financial-reports.view' => 'Melihat laba rugi, neraca, dan neraca saldo',
        ],
        'Karyawan & Jam Kerja' => [
            'employees.view' => 'Melihat data karyawan',
            'employees.create' => 'Menambah karyawan',
            'employees.update' => 'Mengubah karyawan',
            'employees.delete' => 'Menghapus karyawan',
            'work-shifts.view' => 'Melihat jam kerja & hari libur',
            'work-shifts.update' => 'Mengatur jam kerja & hari libur',
        ],
        'Penggajian' => [
            'payroll.view' => 'Melihat proses gaji, slip, dan profil gaji karyawan',
            'payroll.manage' => 'Membuat dan menghitung gaji (draft), mengubah profil gaji karyawan',
            'payroll.approve' => 'Menyetujui, membuka kembali, dan menandai gaji dibayar',
            'payroll.settings' => 'Mengatur komponen gaji, BPJS, PPh 21, dan tabel pajak',
        ],
    ];

    /**
     * Izin bersifat global; role dan akun admin bawaan milik tenant.
     * Dijalankan langsung (`db:seed --class=RolePermissionSeeder`, seperti di
     * DEPLOY.md) tanpa tenant aktif, role disetel untuk tenant #1 seperti
     * sebelum Paketpas multi-tenant. Tenant lain tidak disentuh.
     */
    public function run(): void
    {
        $context = app(TenantContext::class);

        if ($context->id() !== null) {
            $this->seedCurrentTenant();

            return;
        }

        $context->run(1, fn () => $this->seedCurrentTenant());
    }

    private function seedCurrentTenant(): void
    {
        $this->syncPermissions();
        $superAdmin = $this->syncDefaultRoles();

        User::updateOrCreate(
            ['email' => 'admin@paketpas.test'],
            [
                'name' => 'Super Admin',
                'password' => Hash::make('password'),
                'role_id' => $superAdmin->id,
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );
    }

    public function syncPermissions(): void
    {
        foreach ($this->permissions as $group => $items) {
            foreach ($items as $slug => $name) {
                Permission::updateOrCreate(
                    ['slug' => $slug],
                    ['name' => $name, 'group' => $group],
                );
            }
        }
    }

    /**
     * Tiga role bawaan untuk tenant yang sedang aktif. Mengembalikan role
     * Super Admin. Dipakai juga saat membuat tenant baru.
     */
    public function syncDefaultRoles(): Role
    {
        $superAdmin = Role::updateOrCreate(
            ['slug' => 'super-admin'],
            [
                'name' => 'Super Admin',
                'description' => 'Akses penuh ke seluruh modul sistem.',
                'is_super_admin' => true,
            ],
        );
        $superAdmin->permissions()->sync(Permission::pluck('id'));

        $admin = Role::updateOrCreate(
            ['slug' => 'admin'],
            [
                'name' => 'Admin',
                'description' => 'Mengelola operasional gudang dan pengguna.',
                'is_super_admin' => false,
            ],
        );
        // Admin mengelola seluruh operasional, tetapi tidak menghapus
        // pengguna maupun role.
        $admin->permissions()->sync(
            Permission::whereNotIn('slug', ['users.delete', 'roles.delete', 'permissions.update'])->pluck('id'),
        );

        $staff = Role::updateOrCreate(
            ['slug' => 'staff-gudang'],
            [
                'name' => 'Staff Gudang',
                'description' => 'Operasional harian gudang tanpa akses pengaturan.',
                'is_super_admin' => false,
            ],
        );
        $staff->permissions()->sync(
            Permission::whereIn('slug', [
                'dashboard.view',
                // Petugas gudang yang menemukan SKU baru harus bisa langsung
                // mendaftarkannya; menunggu admin berarti paket berhenti.
                'products.view', 'products.create', 'products.update',
                'movements.view', 'movements.export',
                'reports.view', 'reports.export',
                'inbounds.view', 'inbounds.create', 'inbounds.update', 'inbounds.post', 'inbounds.export',
                'outbounds.view', 'outbounds.create', 'outbounds.update', 'outbounds.scan', 'outbounds.post',
                'returns.view', 'returns.create', 'returns.update', 'returns.scan', 'returns.post',
                'imports.view', 'imports.create', 'imports.cancel',
                'suppliers.view', 'suppliers.create',
                'adjustments.view', 'adjustments.create', 'adjustments.update', 'adjustments.post',
                'opnames.view', 'opnames.create', 'opnames.update', 'opnames.post', 'opnames.export',
                'disposals.view', 'disposals.create', 'disposals.post',
                'warehouses.view', 'transfers.view', 'transfers.create', 'transfers.post',
                'locations.view', 'location-moves.view', 'location-moves.create',
                'pick-batches.view', 'pick-batches.create', 'pick-batches.pick',
                'lots.view',
                'claims.view', 'claims.create',
                'stock-forecast.view',
            ])->pluck('id'),
        );

        return $superAdmin;
    }
}
