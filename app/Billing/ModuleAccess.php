<?php

namespace App\Billing;

use App\Models\Tenant;
use App\Tenancy\TenantContext;

/**
 * Modul berbayar yang dibuka lewat paket langganan (lihat docs/BILLING.md,
 * bagian "Modul per paket").
 *
 * Urutan penentuan apakah satu modul terbuka untuk satu tenant:
 *  1. Setelan manual admin platform di halaman Klien
 *     (tenants.module_overrides): "selalu aktif" atau "selalu mati".
 *  2. Tenant tanpa langganan (mis. tenant 1, data lama): terbuka, sama
 *     seperti tenant tanpa langganan tidak dibatasi paket.
 *  3. Selain itu: terbuka hanya bila paket langganannya menyertakan modul
 *     itu (plans.modules).
 *
 * Gagal-tertutup: tanpa tenant, tenant tak dikenal, langganan tanpa paket,
 * atau kode modul tak dikenal berarti tertutup. Menutup modul tidak pernah
 * menghapus data; begitu dibuka lagi semuanya kembali seperti semula.
 */
class ModuleAccess
{
    public const ATTENDANCE = 'attendance';

    public const PAYROLL = 'payroll';

    public const HR_CLAIMS = 'hr_claims';

    public const MULTI_WAREHOUSE = 'multi_warehouse';

    public const LOCATIONS = 'bin_locations';

    public const BATCH_PICKING = 'batch_picking';

    public const MATERIALS = 'materials';

    public const PURCHASING = 'purchasing';

    public const PRODUCTION = 'production';

    public const ACCOUNTING = 'accounting';

    public const LISTING_STUDIO = 'listing_studio';

    public const SETTLEMENTS = 'settlement_recon';

    public const LOTS = 'lot_tracking';
    public const CLAIMS = 'marketplace_claims';

    public const STOCK_FORECAST = 'stock_forecast';

    /**
     * Modul yang bisa dijual terpisah.
     *
     * 'abilities': awalan hak akses (permission) milik modul. Bila modul
     * tertutup, semua hak akses berawalan ini ditolak untuk siapa pun,
     * termasuk Super Admin, jadi menu, tombol, dan halaman ikut hilang.
     *
     * 'requires' (opsional): kode modul lain yang harus terbuka juga, mis.
     * penggajian butuh absensi. Modul tertutup bila salah satunya tertutup.
     */
    public const MODULES = [
        self::ATTENDANCE => [
            'label' => 'Absensi & Karyawan',
            'description' => 'Kehadiran, jadwal & pola shift, tukar shift, koreksi absen, cuti & saldo cuti, lembur, persetujuan berjenjang, pengajuan mandiri karyawan, data karyawan, lokasi & mesin absen, absen dari HP.',
            'abilities' => ['attendance.', 'leaves.', 'attendance-settings.', 'employees.', 'work-shifts.',
                'schedules.', 'corrections.', 'overtimes.', 'hr-requests.'],
        ],
        self::PAYROLL => [
            'label' => 'Penggajian',
            'description' => 'Proses gaji bulanan dari absensi, tunjangan & potongan, BPJS Kesehatan & Ketenagakerjaan, PPh 21 (TER), slip gaji, rekap transfer bank, BPJS, dan pajak.',
            'abilities' => ['payroll.'],
            'requires' => [self::ATTENDANCE],
        ],
        self::HR_CLAIMS => [
            'label' => 'Reimbursement & Kasbon',
            'description' => 'Klaim reimbursement dengan bukti dan batas per jenis, kasbon & pinjaman karyawan dengan cicilan otomatis dipotong dari gaji.',
            'abilities' => ['reimbursements.', 'loans.'],
            'requires' => [self::ATTENDANCE],
        ],
        self::MULTI_WAREHOUSE => [
            'label' => 'Multi Gudang',
            'description' => 'Stok per gudang, pindah stok antar gudang, gudang pengirim pesanan, sumber stok per toko marketplace.',
            'abilities' => ['warehouses.', 'transfers.'],
        ],
        self::LOCATIONS => [
            'label' => 'Lokasi Rak',
            'description' => 'Kode lokasi rak/bin per gudang, stok per lokasi, putaway saat barang masuk, saran lokasi ambil di packing list, pindah antar rak, opname per rak, dan label QR lokasi.',
            'abilities' => ['locations.', 'location-moves.'],
        ],
        self::BATCH_PICKING => [
            'label' => 'Picking Gelombang',
            'description' => 'Pesanan dikelompokkan jadi satu gelombang: barang diambil sekali jalan per SKU dan rak (rute urut lokasi), scan verifikasi di HP supaya tidak salah ambil, lalu disortir ke slot per pesanan sebelum QC Kemas.',
            'abilities' => ['pick-batches.'],
        ],
        self::LOTS => [
            'label' => 'Batch & Kedaluwarsa',
            'description' => 'Kode batch/lot dan tanggal kedaluwarsa per barang per gudang, metode keluar FIFO/FEFO/LIFO, saran batch ambil di packing list, peringatan mendekati kedaluwarsa, dan HPP per batch (FIFO/FEFO).',
            'abilities' => ['lots.'],
        ],
        self::MATERIALS => [
            'label' => 'Bahan Baku',
            'description' => 'Stok bahan baku (kain, benang, cairan) dengan satuan sendiri dan jumlah desimal, kartu stok, dan harga rata-rata.',
            'abilities' => ['materials.', 'material-adjustments.'],
        ],
        self::PURCHASING => [
            'label' => 'Pembelian',
            'description' => 'PO ke pemasok untuk bahan baku maupun barang jadi, penerimaan sebagian, tagihan, dan pembayaran.',
            'abilities' => ['purchase-orders.', 'purchase-bills.'],
        ],
        self::PRODUCTION => [
            'label' => 'Produksi',
            'description' => 'Resep (BOM), perintah produksi, bahan keluar ke produksi (WIP), hasil masuk stok, sisa dan scrap, HPP per barang jadi.',
            'abilities' => ['boms.', 'production-orders.'],
            'requires' => [self::MATERIALS],
        ],
        self::ACCOUNTING => [
            'label' => 'Akuntansi',
            'description' => 'Bagan akun, jurnal otomatis dari stok, pembelian, produksi, dan penjualan, jurnal umum, buku besar, laba rugi, dan neraca.',
            'abilities' => ['accounts.', 'journals.', 'financial-reports.'],
        ],
        self::LISTING_STUDIO => [
            'label' => 'Salin & Terbitkan Produk',
            'description' => 'Terbitkan produk Paketpas ke toko Shopee/TikTok Shop, salin produk dari toko A ke toko B (juga lintas marketplace) dengan pemetaan kategori & atribut, pratinjau, antrean massal, log per produk, dan perbarui listing dari perubahan data barang.',
            'abilities' => ['listing-studio.'],
        ],
        self::SETTLEMENTS => [
            'label' => 'Rekonsiliasi Dana Marketplace',
            'description' => 'Cocokkan dana pencairan Shopee/TikTok Shop dengan pesanan: dana belum cair, selisih dari rincian dana, dana cair untuk pesanan batal/retur, ringkasan per toko, dan tanda sudah diperiksa.',
            'abilities' => ['settlements.'],
        ],
        self::CLAIMS => [
            'label' => 'Klaim Retur & Barang Hilang',
            'description' => 'Lacak retur yang tidak kembali ke gudang, retur yang kembali rusak/tidak sesuai, dan paket hilang/rusak di kurir; ajukan klaim dengan bukti foto, video, dan dokumen, catat keputusan dan dana yang diterima (terhubung ke Rekonsiliasi Dana dan jurnal Akuntansi).',
            'abilities' => ['claims.'],
        ],
        self::STOCK_FORECAST => [
            'label' => 'Prediksi Restock & Stok Mati',
            'description' => 'Kecepatan jual per SKU (per gudang), perkiraan tanggal stok habis, batas pesan memperhitungkan waktu tunggu pemasok, saran jumlah pesan ulang, draf PO sekali klik, tanda stok mati (tidak laku N hari) beserta nilai yang tertahan, dan ringkasannya di laporan harian.',
            'abilities' => ['stock-forecast.'],
        ],
    ];

    public const OVERRIDE_PLAN = 'plan';

    public const OVERRIDE_ON = 'on';

    public const OVERRIDE_OFF = 'off';

    public const OVERRIDE_LABELS = [
        self::OVERRIDE_PLAN => 'Ikut paket',
        self::OVERRIDE_ON => 'Selalu aktif',
        self::OVERRIDE_OFF => 'Selalu mati',
    ];

    /** Kunci atribut request tempat setelan manual per tenant diingat. */
    private const MEMO = 'module_access.overrides';

    public function __construct(private readonly BillingState $billing) {}

    public static function label(string $module): string
    {
        return self::MODULES[$module]['label'] ?? $module;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::MODULES);
    }

    /**
     * Daftar modul untuk tampilan (tanpa awalan hak akses).
     *
     * @return list<array{code: string, label: string, description: string, requires: list<string>}>
     */
    public static function catalog(): array
    {
        return collect(self::MODULES)
            ->map(fn (array $module, string $code) => [
                'code' => $code,
                'label' => $module['label'],
                'description' => $module['description'],
                'requires' => array_values($module['requires'] ?? []),
            ])
            ->values()
            ->all();
    }

    public function enabled(?int $tenantId, string $module): bool
    {
        return $this->enabledVia($tenantId, $module, []);
    }

    /** @param  array<string, true>  $seen  penjaga siklus 'requires' */
    private function enabledVia(?int $tenantId, string $module, array $seen): bool
    {
        if ($tenantId === null || ! isset(self::MODULES[$module]) || isset($seen[$module])) {
            return false;
        }

        foreach (self::MODULES[$module]['requires'] ?? [] as $required) {
            if (! $this->enabledVia($tenantId, $required, $seen + [$module => true])) {
                return false;
            }
        }

        $overrides = $this->overrides($tenantId);

        if ($overrides === null) {
            // Tenant tidak ada (atau sudah dihapus): tertutup.
            return false;
        }

        if (array_key_exists($module, $overrides)) {
            return $overrides[$module];
        }

        $subscription = $this->billing->subscription($tenantId);

        if ($subscription === null) {
            return true;
        }

        return (bool) $subscription->plan?->includesModule($module);
    }

    /** Modul ini menyala untuk tenant yang sedang aktif. */
    public static function active(string $module): bool
    {
        return app(self::class)->enabled(TenantContext::current()->id(), $module);
    }

    /** Dari mana keputusan untuk tenant ini datang, untuk halaman admin. */
    public function source(?int $tenantId, string $module): string
    {
        $overrides = $tenantId === null ? null : $this->overrides($tenantId);

        if ($overrides !== null && array_key_exists($module, $overrides)) {
            return $overrides[$module] ? self::OVERRIDE_ON : self::OVERRIDE_OFF;
        }

        return self::OVERRIDE_PLAN;
    }

    /** Modul pemilik hak akses ini, atau null bila bukan hak akses modul. */
    public static function moduleForAbility(string $ability): ?string
    {
        foreach (self::MODULES as $code => $module) {
            foreach ($module['abilities'] as $prefix) {
                if (str_starts_with($ability, $prefix)) {
                    return $code;
                }
            }
        }

        return null;
    }

    /** Hak akses ini milik modul yang tertutup untuk tenant tersebut. */
    public function deniesAbility(?int $tenantId, string $ability): bool
    {
        $module = self::moduleForAbility($ability);

        return $module !== null && ! $this->enabled($tenantId, $module);
    }

    public function forget(?int $tenantId = null): void
    {
        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);

        if ($tenantId === null) {
            $memo = [];
        } else {
            unset($memo[$tenantId]);
        }

        $attributes->set(self::MEMO, $memo);
    }

    /**
     * Setelan manual tenant, dibaca sekali per request (atau per perintah
     * konsol). Sengaja tidak diingat lintas request, supaya perubahan dari
     * proses lain langsung berlaku.
     *
     * @return array<string, bool>|null null bila tenant tidak ada
     */
    private function overrides(int $tenantId): ?array
    {
        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);

        if (! array_key_exists($tenantId, $memo)) {
            $tenant = Tenant::query()->find($tenantId, ['id', 'module_overrides']);
            $memo[$tenantId] = $tenant === null ? false : $tenant->moduleOverrides();
            $attributes->set(self::MEMO, $memo);
        }

        return $memo[$tenantId] === false ? null : $memo[$tenantId];
    }
}
