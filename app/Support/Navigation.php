<?php

namespace App\Support;

use App\Models\Outbound;
use Illuminate\Support\Collection;

/**
 * Peta menu aplikasi, bergaya sidebar workspace ERPNext.
 *
 * Satu sumber untuk menu samping, breadcrumb di bilah atas, dan pencarian
 * cepat (Ctrl+K). Halaman dikelompokkan menurut
 * pekerjaannya:
 *
 *  - Penjualan: pekerjaan harian pesanan (toko marketplace dan penjualan
 *    manual), packing, antrean kirim, retur, dan toko.
 *  - Transaksi Stok: dokumen yang menggerakkan saldo.
 *  - Master Data: barang dan pemasok.
 *  - Absensi (HRIS): pengajuan & persetujuan, kehadiran, jadwal, cuti &
 *    lembur, karyawan, reimbursement & kasbon, penggajian.
 *  - Laporan: semua yang hanya dibaca.
 *  - Pengaturan: pengguna, akses, dan langganan perusahaan sendiri.
 *  - Admin Platform: hanya untuk pengelola Paketpas (klien, tagihan, paket,
 *    rilis aplikasi Android).
 *
 * Supaya menu samping tetap pendek, halaman yang saling berkaitan digabung
 * di bawah satu menu dan dibuka lewat tab di atas halaman ('tabs'). Setiap
 * tab tetap punya alamat dan hak aksesnya sendiri; tab tidak pernah punya
 * menu samping sendiri, jadi tidak ada menu ganda.
 */
class Navigation
{
    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function definition(): array
    {
        return [
            [
                'key' => 'home',
                'label' => null,
                'items' => [
                    ['label' => 'Beranda', 'icon' => 'home', 'route' => 'admin.dashboard',
                        'match' => 'admin.dashboard', 'can' => 'dashboard.view',
                        'keywords' => 'dashboard ringkasan workspace'],
                    ['label' => 'Persetujuan', 'icon' => 'approval', 'route' => 'admin.approvals.index',
                        'match' => 'admin.approvals.*', 'can' => 'approvals.view',
                        'badge' => fn () => ApprovalCounter::pending() ?: null,
                        'keywords' => 'approval menunggu persetujuan setujui'],
                ],
            ],
            [
                'key' => 'marketplace',
                'label' => 'Penjualan',
                'icon' => 'marketplace',
                'items' => [
                    ['label' => 'Pesanan', 'icon' => 'shopping-cart', 'tabs' => [
                        ['label' => 'Daftar Pesanan', 'icon' => 'shopping-cart', 'route' => 'admin.orders.index',
                            'match' => 'admin.orders.index', 'can' => 'imports.view',
                            // Dokumen pengiriman pesanan marketplace dibuka dari
                            // Pesanan, jadi detailnya juga berada di bawah menu ini.
                            'also' => fn () => static::viewingMarketplaceOutbound(),
                            'keywords' => 'pesanan order marketplace shopee tiktok resi status resi lacak duplikat kembar batal proses'],
                        // Pesanan yang ditarik langsung dari toko terhubung.
                        ['label' => 'Dari Toko', 'icon' => 'store', 'route' => 'admin.channels.orders.index',
                            'match' => 'admin.channels.orders.*', 'can' => 'imports.view',
                            'keywords' => 'pesanan toko shopee tiktok terhubung sinkron tarik pesanan otomatis'],
                        ['label' => 'Packing List', 'icon' => 'list', 'route' => 'admin.orders.packing',
                            'match' => 'admin.orders.packing', 'can' => 'imports.view',
                            'keywords' => 'packing list picking daftar barang dikemas sisa remaining resi'],
                        // Penjualan di luar marketplace (dokumen barang keluar biasa)
                        // dilihat di sini juga, sebagai satu tab Pesanan.
                        ['label' => 'Penjualan Manual', 'icon' => 'outbound', 'route' => 'admin.outbounds.index',
                            'match' => ['admin.outbounds.index', 'admin.outbounds.show', 'admin.outbounds.create', 'admin.outbounds.edit'],
                            'except' => fn () => static::viewingMarketplaceOutbound(),
                            'can' => 'outbounds.view',
                            'create' => ['route' => 'admin.outbounds.create', 'can' => 'outbounds.create'],
                            'keywords' => 'barang keluar penjualan manual reguler pengiriman outbound delivery note surat jalan'],
                    ]],
                    ['label' => 'Stasiun Gudang', 'icon' => 'packing', 'tabs' => [
                        ['label' => 'Picking Gelombang', 'icon' => 'layers', 'route' => 'admin.pick-batches.index',
                            'match' => 'admin.pick-batches.*', 'can' => 'pick-batches.view',
                            'create' => ['route' => 'admin.pick-batches.create', 'can' => 'pick-batches.create'],
                            'keywords' => 'picking gelombang batch picking wave ambil barang sekali jalan sortir slot troli rute rak'],
                        ['label' => 'QC Kemas', 'icon' => 'packing', 'route' => 'admin.outbounds.marketplace',
                            'match' => ['admin.outbounds.marketplace', 'admin.outbounds.scan'], 'can' => 'outbounds.scan',
                            'keywords' => 'qc kemas stasiun packing scan qc resi pesanan marketplace'],
                        ['label' => 'Serah Terima Paket', 'icon' => 'outbound', 'route' => 'admin.outbounds.handover',
                            'match' => 'admin.outbounds.handover', 'can' => 'outbounds.view',
                            'badge' => fn () => HandoverQueueCounter::count() ?: null,
                            'keywords' => 'serah terima paket handover kurir kirim siap kirim antrean'],
                    ]],
                    // Semua urusan retur di satu menu: scan paket yang kembali,
                    // dokumen penerimaan retur, dan pengajuan retur dari toko.
                    ['label' => 'Retur', 'icon' => 'return', 'tabs' => [
                        ['label' => 'Stasiun Retur', 'icon' => 'scan', 'route' => 'admin.returns.marketplace',
                            'match' => ['admin.returns.marketplace', 'admin.returns.scan'], 'can' => 'returns.scan',
                            'keywords' => 'retur scan stasiun pengembalian paket kembali'],
                        ['label' => 'Dokumen Retur', 'icon' => 'return', 'route' => 'admin.returns.index',
                            'match' => ['admin.returns.index', 'admin.returns.show', 'admin.returns.create', 'admin.returns.edit'],
                            'can' => 'returns.view',
                            'create' => ['route' => 'admin.returns.create', 'can' => 'returns.create'],
                            'search' => 'Penerimaan Retur',
                            'keywords' => 'retur pengembalian return penerimaan retur dokumen'],
                        ['label' => 'Retur dari Toko', 'icon' => 'store', 'route' => 'admin.channels.returns.index',
                            'match' => 'admin.channels.returns.*', 'can' => 'channels.view',
                            'keywords' => 'retur toko shopee tiktok pengembalian refund pengajuan pembeli'],
                        ['label' => 'Klaim', 'icon' => 'shield', 'route' => 'admin.claims.index',
                            'match' => 'admin.claims.*', 'can' => 'claims.view',
                            'search' => 'Klaim Retur & Barang Hilang',
                            'keywords' => 'klaim retur tidak kembali paket hilang rusak kurir ekspedisi banding ganti rugi kompensasi bukti video'],
                    ]],
                    ['label' => 'Toko Marketplace', 'icon' => 'store', 'tabs' => [
                        ['label' => 'Toko', 'icon' => 'store', 'route' => 'admin.channels.index',
                            'match' => 'admin.channels.index', 'can' => 'channels.view',
                            'keywords' => 'toko marketplace shopee tiktok hubungkan integrasi kirim stok sinkron'],
                        ['label' => 'Pemetaan SKU', 'icon' => 'tag', 'route' => 'admin.channels.listings.index',
                            'match' => 'admin.channels.listings.*', 'can' => 'channels.view',
                            'keywords' => 'pemetaan sku listing produk varian marketplace cocokkan mapping'],
                        ['label' => 'Harga', 'icon' => 'trending-up', 'route' => 'admin.channels.prices.index',
                            'match' => 'admin.channels.prices.*', 'can' => 'prices.view',
                            'keywords' => 'harga jual markup margin hpp batas bawah kirim harga marketplace'],
                        ['label' => 'Salin Produk', 'icon' => 'copy', 'route' => 'admin.channels.studio.index',
                            'match' => 'admin.channels.studio.*', 'can' => 'listing-studio.view',
                            'keywords' => 'salin produk terbitkan upload produk ke shopee tiktok copy listing toko a ke toko b duplikat produk kategori atribut massal perbarui listing'],
                        ['label' => 'Alokasi Stok', 'icon' => 'layers', 'route' => 'admin.channels.allocations.index',
                            'match' => 'admin.channels.allocations.*', 'can' => 'channels.view',
                            'keywords' => 'alokasi stok jatah toko persen bagi stok marketplace oversell'],
                        ['label' => 'Riwayat Sinkron', 'icon' => 'history', 'route' => 'admin.channels.logs.index',
                            'match' => 'admin.channels.logs.*', 'can' => 'channels.view',
                            'keywords' => 'riwayat sinkron log galat error webhook marketplace'],
                    ]],
                ],
            ],
            [
                'key' => 'stock',
                'label' => 'Transaksi Stok',
                'icon' => 'layers',
                'items' => [
                    ['label' => 'Barang Masuk', 'icon' => 'inbound', 'route' => 'admin.inbounds.index',
                        'match' => 'admin.inbounds.*', 'can' => 'inbounds.view',
                        'create' => ['route' => 'admin.inbounds.create', 'can' => 'inbounds.create'],
                        'keywords' => 'barang masuk penerimaan barang pemasok inbound purchase receipt'],
                    ['label' => 'Koli', 'icon' => 'box', 'route' => 'admin.cartons.index',
                        'match' => 'admin.cartons.*', 'can' => 'inbounds.view',
                        'keywords' => 'koli kolian karton kardus dus qr label scan lacak tracking carton'],
                    ['label' => 'Pindah Stok', 'icon' => 'move', 'route' => 'admin.transfers.index',
                        'match' => 'admin.transfers.*', 'can' => 'transfers.view',
                        'create' => ['route' => 'admin.transfers.create', 'can' => 'transfers.create'],
                        'keywords' => 'pindah stok transfer antar gudang mutasi gudang'],
                    ['label' => 'Putaway & Pindah Rak', 'icon' => 'move', 'route' => 'admin.location-moves.index',
                        'match' => 'admin.location-moves.*', 'can' => 'location-moves.view',
                        'create' => ['route' => 'admin.location-moves.create', 'can' => 'location-moves.create'],
                        'keywords' => 'putaway simpan ke rak pindah rak pindah lokasi bin belum ditempatkan'],
                    ['label' => 'Koreksi Stok', 'icon' => 'sliders', 'tabs' => [
                        ['label' => 'Stok Opname', 'icon' => 'opname', 'route' => 'admin.opnames.index',
                            'match' => 'admin.opnames.*', 'can' => 'opnames.view',
                            'create' => ['route' => 'admin.opnames.create', 'can' => 'opnames.create'],
                            'keywords' => 'hitung fisik stock take opname'],
                        ['label' => 'Penyesuaian', 'icon' => 'sliders', 'route' => 'admin.adjustments.index',
                            'match' => 'admin.adjustments.*', 'can' => 'adjustments.view',
                            'create' => ['route' => 'admin.adjustments.create', 'can' => 'adjustments.create'],
                            'search' => 'Penyesuaian Stok',
                            'keywords' => 'koreksi adjustment stock reconciliation penyesuaian stok'],
                        ['label' => 'Stok Karantina', 'icon' => 'damaged', 'route' => 'admin.disposals.index',
                            'match' => 'admin.disposals.*', 'can' => 'disposals.view',
                            'create' => ['route' => 'admin.disposals.create', 'can' => 'disposals.create'],
                            'keywords' => 'rusak pemusnahan disposal damaged retur pemasok supplier return klaim'],
                    ]],
                ],
            ],
            [
                'key' => 'master',
                'label' => 'Master Data',
                'icon' => 'box',
                'items' => [
                    ['label' => 'Barang', 'icon' => 'box', 'route' => 'admin.products.index',
                        'match' => 'admin.products.*', 'can' => 'products.view',
                        'create' => ['route' => 'admin.products.create', 'can' => 'products.create'],
                        'keywords' => 'item produk sku barcode stok kartu stok daftar barang varian variasi warna ukuran'],
                    ['label' => 'Pemasok', 'icon' => 'supplier', 'route' => 'admin.suppliers.index',
                        'match' => 'admin.suppliers.*', 'can' => 'suppliers.view',
                        'create' => ['route' => 'admin.suppliers.create', 'can' => 'suppliers.create'],
                        'keywords' => 'supplier vendor'],
                    ['label' => 'Gudang', 'icon' => 'warehouse', 'route' => 'admin.warehouses.index',
                        'match' => 'admin.warehouses.*', 'can' => 'warehouses.view',
                        'keywords' => 'gudang warehouse lokasi cabang multi gudang stok per gudang'],
                    ['label' => 'Lokasi Rak', 'icon' => 'map-pin', 'route' => 'admin.locations.index',
                        'match' => 'admin.locations.*', 'can' => 'locations.view',
                        'keywords' => 'lokasi rak bin slot kode lokasi label qr lokasi isi rak'],
                    ['label' => 'Batch & Kedaluwarsa', 'icon' => 'calendar', 'route' => 'admin.lots.index',
                        'match' => 'admin.lots.*', 'can' => 'lots.view',
                        'keywords' => 'batch lot kedaluwarsa expired exp fifo fefo lifo tanggal kadaluarsa'],
                ],
            ],
            [
                // Modul opsional Bahan Baku, Pembelian, Produksi. Menu hilang
                // sendiri bila modulnya mati (hak aksesnya ditolak ModuleAccess).
                'key' => 'production',
                'label' => 'Produksi & Pembelian',
                'icon' => 'factory',
                'items' => [
                    ['label' => 'Pembelian', 'icon' => 'cart-in', 'tabs' => [
                        ['label' => 'Purchase Order', 'icon' => 'cart-in', 'route' => 'admin.purchase-orders.index',
                            'match' => 'admin.purchase-orders.*', 'can' => 'purchase-orders.view',
                            'create' => ['route' => 'admin.purchase-orders.create', 'can' => 'purchase-orders.create'],
                            'keywords' => 'po purchase order pembelian pesan pemasok supplier terima barang penerimaan'],
                        ['label' => 'Tagihan Pemasok', 'icon' => 'wallet', 'route' => 'admin.purchase-bills.index',
                            'match' => 'admin.purchase-bills.*', 'can' => 'purchase-bills.view',
                            'keywords' => 'tagihan faktur utang hutang bayar pemasok jatuh tempo'],
                    ]],
                    ['label' => 'Produksi', 'icon' => 'factory', 'tabs' => [
                        ['label' => 'Perintah Produksi', 'icon' => 'factory', 'route' => 'admin.production-orders.index',
                            'match' => 'admin.production-orders.*', 'can' => 'production-orders.view',
                            'create' => ['route' => 'admin.production-orders.create', 'can' => 'production-orders.create'],
                            'keywords' => 'produksi rencana produksi wip jahit konveksi hasil scrap sisa bahan'],
                        ['label' => 'Resep (BOM)', 'icon' => 'clipboard', 'route' => 'admin.boms.index',
                            'match' => 'admin.boms.*', 'can' => 'boms.view',
                            'create' => ['route' => 'admin.boms.create', 'can' => 'boms.update'],
                            'keywords' => 'resep bom bill of material komposisi bahan per barang'],
                    ]],
                    ['label' => 'Bahan Baku', 'icon' => 'material', 'tabs' => [
                        ['label' => 'Daftar Bahan', 'icon' => 'material', 'route' => 'admin.materials.index',
                            'match' => 'admin.materials.*', 'can' => 'materials.view',
                            'create' => ['route' => 'admin.materials.create', 'can' => 'materials.create'],
                            'keywords' => 'bahan baku kain benang kancing meter kg liter stok bahan material'],
                        ['label' => 'Penyesuaian Bahan', 'icon' => 'sliders', 'route' => 'admin.material-adjustments.index',
                            'match' => 'admin.material-adjustments.*', 'can' => 'material-adjustments.view',
                            'create' => ['route' => 'admin.material-adjustments.create', 'can' => 'material-adjustments.create'],
                            'keywords' => 'stok awal bahan opname bahan koreksi bahan rusak hilang'],
                    ]],
                ],
            ],
            [
                'key' => 'accounting',
                'label' => 'Keuangan',
                'icon' => 'book',
                'items' => [
                    ['label' => 'Laporan Keuangan', 'icon' => 'calculator', 'tabs' => [
                        ['label' => 'Laba Rugi', 'icon' => 'trending-up', 'route' => 'admin.financial-reports.profit-loss',
                            'match' => 'admin.financial-reports.profit-loss', 'can' => 'financial-reports.view',
                            'keywords' => 'laba rugi profit loss pendapatan beban hpp untung'],
                        ['label' => 'Neraca', 'icon' => 'calculator', 'route' => 'admin.financial-reports.balance-sheet',
                            'match' => 'admin.financial-reports.balance-sheet', 'can' => 'financial-reports.view',
                            'keywords' => 'neraca balance sheet aset kewajiban ekuitas modal'],
                        ['label' => 'Neraca Saldo', 'icon' => 'list', 'route' => 'admin.financial-reports.trial-balance',
                            'match' => 'admin.financial-reports.trial-balance', 'can' => 'financial-reports.view',
                            'keywords' => 'neraca saldo trial balance'],
                    ]],
                    ['label' => 'Jurnal & Akun', 'icon' => 'book', 'tabs' => [
                        ['label' => 'Jurnal', 'icon' => 'book', 'route' => 'admin.journals.index',
                            'match' => 'admin.journals.*', 'can' => 'journals.view',
                            'create' => ['route' => 'admin.journals.create', 'can' => 'journals.create'],
                            'keywords' => 'jurnal umum journal entry debit kredit'],
                        ['label' => 'Bagan Akun', 'icon' => 'list', 'route' => 'admin.accounts.index',
                            'match' => 'admin.accounts.*', 'can' => 'accounts.view',
                            'keywords' => 'bagan akun chart of account coa buku besar ledger'],
                    ]],
                ],
            ],
            [
                'key' => 'attendance',
                'label' => 'Absensi',
                'icon' => 'clock',
                'items' => [
                    ['label' => 'Pengajuan Saya', 'icon' => 'user', 'route' => 'admin.self-service.index',
                        'match' => 'admin.self-service.*', 'can' => 'hr-requests.self-service',
                        // Super Admin lolos semua izin; menu ini hanya untuk akun karyawan.
                        'when' => fn () => auth()->user()?->tenant_id !== null && auth()->user()->employee()->exists() && (bool) module_setting('hr.self_service'),
                        'keywords' => 'pengajuan saya ess self service ajukan cuti izin lembur koreksi absen tukar shift reimbursement kasbon slip gaji saldo cuti jadwal saya'],
                    ['label' => 'Persetujuan HR', 'icon' => 'approval', 'route' => 'admin.hr-requests.index',
                        'match' => 'admin.hr-requests.*', 'can' => 'hr-requests.inbox',
                        'badge' => fn () => HrApprovalCounter::waiting() ?: null,
                        'keywords' => 'persetujuan pengajuan karyawan setujui tolak cuti izin lembur koreksi tukar shift reimbursement kasbon approval berjenjang atasan'],
                    ['label' => 'Kehadiran', 'icon' => 'clock', 'tabs' => [
                        ['label' => 'Harian', 'icon' => 'clock', 'route' => 'admin.attendance.index',
                            'match' => ['admin.attendance.index', 'admin.attendance.employee'], 'can' => 'attendance.view',
                            'search' => 'Absensi Harian',
                            'keywords' => 'absensi absen hadir telat masuk pulang fingerprint selfie karyawan hari ini harian live attendance'],
                        ['label' => 'Rekap', 'icon' => 'calendar-days', 'route' => 'admin.attendance.report',
                            'match' => 'admin.attendance.report', 'can' => 'attendance.view',
                            'search' => 'Rekap Absensi',
                            'keywords' => 'rekap absensi bulanan kehadiran persen telat tidak hadir'],
                        ['label' => 'Koreksi Absen', 'icon' => 'pencil', 'route' => 'admin.attendance-corrections.index',
                            'match' => 'admin.attendance-corrections.*', 'can' => 'corrections.view',
                            'keywords' => 'koreksi absen lupa absen lupa tap jam masuk pulang perbaiki'],
                    ]],
                    ['label' => 'Jadwal Kerja', 'icon' => 'calendar-days', 'tabs' => [
                        ['label' => 'Jadwal Shift', 'icon' => 'calendar-days', 'route' => 'admin.schedules.index',
                            'match' => 'admin.schedules.*', 'can' => 'schedules.view',
                            'keywords' => 'jadwal shift roster mingguan atur shift libur karyawan'],
                        ['label' => 'Pola Shift', 'icon' => 'refresh', 'route' => 'admin.shift-patterns.index',
                            'match' => 'admin.shift-patterns.*', 'can' => 'schedules.view',
                            'keywords' => 'pola shift rotasi bergilir pagi siang malam libur berulang'],
                        ['label' => 'Jam Kerja & Libur', 'icon' => 'clock', 'route' => 'admin.work-shifts.index',
                            'match' => 'admin.work-shifts.*', 'can' => 'work-shifts.view',
                            'search' => 'Jam Kerja',
                            'keywords' => 'jam kerja shift toleransi telat hari libur nasional cuti bersama kalender libur'],
                    ]],
                    ['label' => 'Cuti & Lembur', 'icon' => 'calendar', 'tabs' => [
                        ['label' => 'Cuti, Izin & Sakit', 'icon' => 'calendar', 'route' => 'admin.attendance-leaves.index',
                            'match' => 'admin.attendance-leaves.*', 'can' => 'leaves.view',
                            'create' => ['route' => 'admin.attendance-leaves.create', 'can' => 'leaves.create'],
                            'keywords' => 'izin sakit cuti libur tidak masuk surat dokter'],
                        ['label' => 'Saldo Cuti', 'icon' => 'calculator', 'route' => 'admin.leave-balances.index',
                            'match' => 'admin.leave-balances.*', 'can' => 'leaves.balances',
                            'keywords' => 'saldo cuti sisa cuti jatah cuti tahunan hak cuti penyesuaian'],
                        ['label' => 'Lembur', 'icon' => 'clock', 'route' => 'admin.overtimes.index',
                            'match' => 'admin.overtimes.*', 'can' => 'overtimes.view',
                            'keywords' => 'lembur overtime jam lembur pengali pp 35 upah lembur'],
                        ['label' => 'Jenis Cuti', 'icon' => 'list', 'route' => 'admin.leave-types.index',
                            'match' => 'admin.leave-types.*', 'can' => 'leaves.types',
                            'keywords' => 'jenis cuti cuti melahirkan cuti menikah cuti khusus kuota'],
                    ]],
                    ['label' => 'Karyawan', 'icon' => 'users', 'tabs' => [
                        ['label' => 'Data Karyawan', 'icon' => 'users', 'route' => 'admin.employees.index',
                            'match' => 'admin.employees.*', 'can' => 'employees.view',
                            'create' => ['route' => 'admin.employees.create', 'can' => 'employees.create'],
                            'keywords' => 'karyawan pegawai staf pin mesin metode absen atasan kontrak'],
                        ['label' => 'Jabatan', 'icon' => 'clipboard', 'route' => 'admin.job-positions.index',
                            'match' => 'admin.job-positions.*', 'can' => 'employees.view',
                            'keywords' => 'jabatan posisi peran bawaan karyawan'],
                        ['label' => 'Lokasi & Mesin Absen', 'icon' => 'map-pin', 'route' => 'admin.attendance-settings.index',
                            'match' => 'admin.attendance-settings.*', 'can' => 'attendance-settings.view',
                            'keywords' => 'lokasi gps radius mesin fingerprint zkteco selfie absen hp'],
                    ]],
                    ['label' => 'Reimbursement & Kasbon', 'icon' => 'receipt', 'tabs' => [
                        ['label' => 'Reimbursement', 'icon' => 'receipt', 'route' => 'admin.reimbursements.index',
                            'match' => ['admin.reimbursements.*', 'admin.reimbursement-types.*'], 'can' => 'reimbursements.view',
                            'keywords' => 'reimbursement klaim biaya penggantian nota bensin pengobatan'],
                        ['label' => 'Kasbon & Pinjaman', 'icon' => 'wallet', 'route' => 'admin.employee-loans.index',
                            'match' => 'admin.employee-loans.*', 'can' => 'loans.view',
                            'keywords' => 'kasbon pinjaman karyawan cicilan potong gaji'],
                    ]],
                    ['label' => 'Penggajian', 'icon' => 'wallet', 'tabs' => [
                        ['label' => 'Proses Gaji', 'icon' => 'wallet', 'route' => 'admin.payroll.index',
                            'match' => 'admin.payroll.*', 'can' => 'payroll.view',
                            'keywords' => 'gaji payroll penggajian slip gaji transfer gaji bulanan thr bonus lembur'],
                        ['label' => 'Profil Gaji', 'icon' => 'users', 'route' => 'admin.payroll-employees.index',
                            'match' => 'admin.payroll-employees.*', 'can' => 'payroll.view',
                            'keywords' => 'gaji pokok upah harian ptkp npwp rekening bank bpjs karyawan'],
                        ['label' => 'Komponen Gaji', 'icon' => 'clipboard', 'route' => 'admin.payroll-components.index',
                            'match' => 'admin.payroll-components.*', 'can' => 'payroll.view',
                            'keywords' => 'tunjangan potongan uang makan transport koperasi kasbon komponen'],
                        ['label' => 'Tabel Pajak', 'icon' => 'percent', 'route' => 'admin.payroll-tax.index',
                            'match' => 'admin.payroll-tax.*', 'can' => 'payroll.view',
                            'keywords' => 'pph 21 ter tarif efektif pasal 17 pajak karyawan'],
                    ]],
                ],
            ],
            [
                'key' => 'report',
                'label' => 'Laporan',
                'icon' => 'report',
                'items' => [
                    ['label' => 'Laporan Stok', 'icon' => 'chart', 'tabs' => [
                        ['label' => 'Saldo & Perputaran', 'icon' => 'chart', 'route' => 'admin.reports.stock',
                            'match' => 'admin.reports.stock', 'can' => 'reports.view',
                            'keywords' => 'stock balance saldo laporan stok perputaran cepat lambat laku fast slow moving'],
                        ['label' => 'Mutasi Stok', 'icon' => 'move', 'route' => 'admin.movements.index',
                            'match' => 'admin.movements.*', 'can' => 'movements.view',
                            'keywords' => 'stock ledger pergerakan riwayat'],
                        ['label' => 'Nilai Persediaan & HPP', 'icon' => 'calculator', 'route' => 'admin.reports.inventory-valuation',
                            'match' => 'admin.reports.inventory-valuation', 'can' => 'inventory-valuation.view',
                            'keywords' => 'nilai persediaan valuasi stok hpp harga pokok bahan baku wip'],
                        ['label' => 'Kebutuhan Restock', 'icon' => 'restock', 'route' => 'admin.reports.restock',
                            'match' => 'admin.reports.restock', 'can' => 'reports.view',
                            'keywords' => 'restock reorder menipis pembelian'],
                        ['label' => 'Prediksi Stok', 'icon' => 'trending-up', 'route' => 'admin.reports.forecast',
                            'match' => 'admin.reports.forecast*', 'can' => 'stock-forecast.view',
                            'keywords' => 'prediksi stok habis kapan habis kecepatan jual laju penjualan pesan ulang reorder point lead time waktu tunggu stok mati dead stock tidak laku barang diam slow moving'],
                    ]],
                    ['label' => 'Laporan Penjualan', 'icon' => 'trending-up', 'tabs' => [
                        // Ringkasan Bisnis punya tab isi sendiri (?tab=) di dalam halamannya.
                        ['label' => 'Ringkasan Bisnis', 'icon' => 'trending-up', 'route' => 'admin.reports.owner',
                            'match' => 'admin.reports.owner*', 'can' => 'owner-reports.view',
                            'keywords' => 'ringkasan bisnis laporan owner pemilik omzet laba hpp penjualan pendapatan terlaris tidak laku retur ketepatan kirim telat penalti umur stok kinerja tim produktivitas'],
                        ['label' => 'Laba per Pesanan', 'icon' => 'chart', 'route' => 'admin.channels.profit.index',
                            'match' => 'admin.channels.profit.*', 'can' => 'channels.view',
                            'keywords' => 'laba untung pesanan potongan komisi ongkir hpp margin marketplace'],
                        ['label' => 'Rekonsiliasi Dana', 'icon' => 'wallet', 'route' => 'admin.channels.settlements.index',
                            'match' => 'admin.channels.settlements.*', 'can' => 'settlements.view',
                            'keywords' => 'rekonsiliasi dana pencairan escrow saldo penjual cair belum cair selisih settlement payout marketplace'],
                        ['label' => 'Resi per Hari', 'icon' => 'calendar-days', 'route' => 'admin.imports.daily',
                            'match' => 'admin.imports.daily*', 'can' => 'imports.view',
                            'keywords' => 'resi harian rekap'],
                        ['label' => 'Resi per Ekspedisi', 'icon' => 'outbound', 'route' => 'admin.imports.couriers',
                            'match' => 'admin.imports.couriers', 'can' => 'imports.view',
                            'keywords' => 'kurir ekspedisi courier'],
                    ]],
                ],
            ],
            [
                'key' => 'settings',
                'label' => 'Pengaturan',
                'icon' => 'settings',
                'items' => [
                    ['label' => 'Pengguna & Akses', 'icon' => 'users', 'tabs' => [
                        ['label' => 'Pengguna', 'icon' => 'users', 'route' => 'admin.users.index',
                            'match' => 'admin.users.*', 'can' => 'users.view',
                            'create' => ['route' => 'admin.users.create', 'can' => 'users.create'],
                            'keywords' => 'user akun karyawan'],
                        ['label' => 'Peran', 'icon' => 'shield', 'route' => 'admin.roles.index',
                            'match' => 'admin.roles.*', 'can' => 'roles.view',
                            'create' => ['route' => 'admin.roles.create', 'can' => 'roles.create'],
                            // Hak akses diatur di dalam Peran; halaman Hak Akses
                            // lama hanya mengarah ke sini.
                            'keywords' => 'role peran hak akses permission izin matriks'],
                    ]],
                    ['label' => 'Pengaturan Modul', 'icon' => 'sliders', 'route' => 'admin.settings.index',
                        'match' => 'admin.settings.*', 'can' => 'settings.view',
                        'keywords' => 'pengaturan modul setelan konfigurasi opsi batas kirim selfie bpjs pajak aturan'],
                    ['label' => 'Akses API Stok', 'icon' => 'api', 'route' => 'admin.stock-api-access.index',
                        'match' => 'admin.stock-api-access.*', 'can' => 'stock-api-access.view',
                        'keywords' => 'api ip whitelist integrasi'],
                    ['label' => 'Langganan', 'icon' => 'calendar', 'route' => 'admin.billing.index',
                        'match' => 'admin.billing.*', 'can' => 'billing.view',
                        'keywords' => 'langganan paket tagihan invoice bayar pemakaian batas'],
                ],
            ],
            [
                // Khusus admin platform (pengelola Paketpas). Klien tidak
                // pernah melihat kelompok ini, jadi tidak tercampur dengan
                // pengaturan perusahaannya sendiri.
                'key' => 'platform',
                'label' => 'Admin Platform',
                'icon' => 'settings',
                'items' => [
                    ['label' => 'Ringkasan Pemilik', 'icon' => 'report', 'route' => 'admin.platform.overview',
                        'match' => 'admin.platform.overview', 'can' => 'platform.tenants',
                        'keywords' => 'ringkasan pemilik saas mrr pendapatan klien kontrak dashboard platform'],
                    ['label' => 'Klien', 'icon' => 'users', 'route' => 'admin.platform.tenants.index',
                        'match' => 'admin.platform.tenants.*', 'can' => 'platform.tenants',
                        'keywords' => 'tenant klien perusahaan platform'],
                    ['label' => 'Tagihan Klien', 'icon' => 'report', 'route' => 'admin.platform.billing.index',
                        'match' => 'admin.platform.billing.*', 'can' => 'platform.billing',
                        'keywords' => 'tagihan klien invoice pembayaran transfer konfirmasi langganan platform'],
                    ['label' => 'Paket Langganan', 'icon' => 'layers', 'route' => 'admin.platform.plans.index',
                        'match' => 'admin.platform.plans.*', 'can' => 'platform.billing',
                        'keywords' => 'paket harga plan batas platform'],
                    ['label' => 'Kunci Marketplace', 'icon' => 'key', 'route' => 'admin.platform.marketplace-credentials.index',
                        'match' => 'admin.platform.marketplace-credentials.*', 'can' => 'platform.marketplace',
                        'keywords' => 'kunci api shopee tiktok partner key app secret open platform kredensial marketplace'],
                    ['label' => 'Aplikasi Android', 'icon' => 'phone', 'route' => 'admin.mobile-app.index',
                        'match' => 'admin.mobile-app.*', 'can' => 'mobile-app.view',
                        'keywords' => 'apk android hp update pembaruan versi scan'],
                ],
            ],
        ];
    }

    /**
     * Kelompok menu yang boleh dilihat pengguna saat ini, lengkap dengan
     * status aktif. Kelompok tanpa satu pun halaman yang boleh dibuka hilang.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sections(): array
    {
        // Dipakai menu samping, breadcrumb, dan pencarian dalam satu
        // permintaan — cukup dihitung sekali.
        $attributes = request()->attributes;

        if ($attributes->has('navigation.sections')) {
            return $attributes->get('navigation.sections');
        }

        $sections = (function () {
            $user = auth()->user();

            return collect(static::definition())
                ->map(function (array $section) use ($user) {
                    $items = collect($section['items'])
                        ->map(function (array $item) use ($user) {
                            // Menu tanpa tab diperlakukan sebagai satu tab.
                            $tabs = collect($item['tabs'] ?? [$item])
                                ->filter(fn (array $tab) => ! isset($tab['when']) || ($tab['when'])())
                                ->filter(fn (array $tab) => $tab['can'] === null || $user?->can($tab['can']))
                                ->map(fn (array $tab) => static::resolvePage($tab, $user))
                                ->values();

                            if ($tabs->isEmpty()) {
                                return null;
                            }

                            $first = $tabs->first();
                            $badge = $tabs->sum(fn (array $tab) => (int) $tab['badge']);

                            return [
                                'label' => $item['label'],
                                'icon' => $item['icon'],
                                'route' => $first['route'],
                                'href' => $first['href'],
                                'active' => $tabs->contains('active', true),
                                'badge' => $badge ?: null,
                                'keywords' => $tabs->pluck('keywords')->implode(' '),
                                'create' => isset($item['tabs']) ? null : $first['create'],
                                // Tab hanya tampil bila menu memang dibagi tab.
                                'tabs' => isset($item['tabs']) ? $tabs->all() : [],
                            ];
                        })
                        ->filter()
                        ->values()
                        ->all();

                    return [
                        'key' => $section['key'],
                        'label' => $section['label'],
                        'icon' => $section['icon'] ?? null,
                        'items' => $items,
                        'active' => collect($items)->contains('active', true),
                    ];
                })
                ->filter(fn (array $section) => count($section['items']) > 0)
                ->values()
                ->all();
        })();

        $attributes->set('navigation.sections', $sections);

        return $sections;
    }

    /**
     * Satu halaman (tab) yang boleh dibuka, lengkap dengan status aktifnya.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    protected static function resolvePage(array $page, $user): array
    {
        return [
            'label' => $page['label'],
            'search' => $page['search'] ?? $page['label'],
            'icon' => $page['icon'],
            'route' => $page['route'],
            'href' => route($page['route']),
            'active' => (request()->routeIs($page['match']) && ! (isset($page['except']) && ($page['except'])()))
                || (isset($page['also']) && ($page['also'])()),
            'badge' => isset($page['badge']) ? ($page['badge'])() : null,
            'keywords' => $page['keywords'] ?? '',
            'create' => isset($page['create']) && $user?->can($page['create']['can'])
                ? route($page['create']['route'])
                : null,
        ];
    }

    /**
     * Alamat halaman pertama di menu yang boleh dibuka pengguna, selain
     * Beranda. Dipakai sebagai tujuan setelah masuk bagi pengguna yang tidak
     * boleh melihat dashboard.
     */
    public static function firstPage(): ?string
    {
        foreach (static::sections() as $section) {
            foreach ($section['items'] as $item) {
                if ($item['route'] !== 'admin.dashboard') {
                    return $item['href'];
                }
            }
        }

        return null;
    }

    /**
     * Sedang membuka detail atau form dokumen pengiriman pesanan marketplace?
     *
     * Dokumen itu dibuat otomatis oleh QC Kemas dan dibuka dari Pesanan,
     * bukan bagian dari Penjualan Manual.
     */
    protected static function viewingMarketplaceOutbound(): bool
    {
        if (! request()->routeIs('admin.outbounds.show', 'admin.outbounds.edit')) {
            return false;
        }

        $outbound = request()->route('outbound');

        return $outbound instanceof Outbound && $outbound->isMarketplace();
    }

    /**
     * Kelompok dan halaman yang sedang dibuka.
     *
     * @return array{section: ?array<string, mixed>, item: ?array<string, mixed>, tab: ?array<string, mixed>}
     */
    public static function current(): array
    {
        foreach (static::sections() as $section) {
            foreach ($section['items'] as $item) {
                if ($item['active']) {
                    $tab = collect($item['tabs'])->firstWhere('active', true);

                    return ['section' => $section, 'item' => $item, 'tab' => $tab];
                }
            }
        }

        return ['section' => null, 'item' => null, 'tab' => null];
    }

    /**
     * Tab halaman yang sedang dibuka, ditampilkan di atas isi halaman.
     *
     * Hanya muncul di halaman utama tiap tab (daftar), bukan di detail atau
     * form, dan hanya bila pengguna boleh membuka lebih dari satu tab.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tabs(): array
    {
        ['item' => $item, 'tab' => $tab] = static::current();

        if (! $item || ! $tab || count($item['tabs']) < 2 || ! request()->routeIs($tab['route'])) {
            return [];
        }

        return $item['tabs'];
    }

    /**
     * Breadcrumb navbar: kelompok › halaman › (judul halaman detail).
     *
     * @return array<int, array{label: string, href: ?string}>
     */
    public static function breadcrumbs(?string $title = null): array
    {
        ['section' => $section, 'item' => $item, 'tab' => $tab] = static::current();

        if (! $item) {
            return $title ? [['label' => $title, 'href' => null]] : [];
        }

        $crumbs = [];

        if ($section['label']) {
            $crumbs[] = ['label' => $section['label'], 'href' => null];
        }

        // Menu bertab: kelompok › menu › tab › (judul detail).
        $page = $tab && count($item['tabs']) > 1 ? $tab : null;
        $onIndex = request()->routeIs(($page ?? $item)['route']);

        if ($page) {
            $crumbs[] = ['label' => $item['label'], 'href' => $item['href']];
        }

        $last = $page ?? $item;
        $crumbs[] = ['label' => $last['label'], 'href' => $onIndex ? null : $last['href']];

        if (! $onIndex && $title && $title !== $last['label']) {
            $crumbs[] = ['label' => $title, 'href' => null];
        }

        return $crumbs;
    }

    /**
     * Isi pencarian cepat: semua halaman yang boleh dibuka, ditambah pintasan
     * "buat baru" untuk dokumen yang boleh dibuat.
     *
     * @return Collection<int, array<string, string>>
     */
    public static function searchIndex(): Collection
    {
        $entries = collect();

        foreach (static::sections() as $section) {
            foreach ($section['items'] as $item) {
                // Setiap tab tetap bisa dicari langsung dengan namanya sendiri.
                $pages = $item['tabs'] ?: [array_merge($item, ['search' => $item['label']])];

                foreach ($pages as $page) {
                    $entries->push([
                        'label' => $page['search'],
                        'group' => $section['label'] ?? 'Umum',
                        'href' => $page['href'],
                        'icon' => $page['icon'],
                        'keywords' => trim($page['keywords'].' '.$item['label']),
                    ]);

                    if ($page['create']) {
                        $entries->push([
                            'label' => 'Buat '.$page['search'].' Baru',
                            'group' => 'Buat Baru',
                            'href' => $page['create'],
                            'icon' => 'plus',
                            'keywords' => 'tambah baru new '.$page['keywords'],
                        ]);
                    }
                }
            }
        }

        $entries->push([
            'label' => 'Profil Saya',
            'group' => 'Akun',
            'href' => route('profile.edit'),
            'icon' => 'user',
            'keywords' => 'akun password kata sandi profil',
        ]);

        return $entries;
    }
}
