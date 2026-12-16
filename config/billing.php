<?php

use App\Billing\Gateways\FakeGateway;
use App\Billing\Gateways\ManualTransferGateway;

/*
 * Langganan dan tagihan klien Paketpas (tahap 5). Detail di docs/BILLING.md.
 *
 * Harga paket TIDAK ada di sini: paket dan harganya diatur admin platform
 * di halaman Paket. Nilai-nilai di bawah hanya bawaan yang aman.
 */
return [

    // Job harian (perpanjangan, invoice, tunggakan, penangguhan) hanya
    // dijadwalkan bila ini true. Bawaan mati.
    'scheduler_enabled' => (bool) env('BILLING_SCHEDULER_ENABLED', false),

    'currency' => 'IDR',

    // Lama trial bila paket tidak menentukan sendiri.
    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),

    // Invoice periode berikutnya dibuat sekian hari sebelum periode berakhir;
    // jatuh temponya di akhir periode.
    'invoice_days_before' => (int) env('BILLING_INVOICE_DAYS_BEFORE', 7),

    // Setelah jatuh tempo lewat tanpa pembayaran: status "menunggak" selama
    // masa tenggang ini, lalu ditangguhkan (hanya baca, data tetap ada).
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 7),

    // Kontrak sewa minimal (bulan) bila klien tidak punya angka sendiri.
    // Harga yang disetujui Ega: sewa minimal 6 bulan.
    'min_contract_months' => (int) env('BILLING_MIN_CONTRACT_MONTHS', 6),

    // Bawaan invoice sekali bayar "Implementasi & Kustomisasi" (rupiah).
    // Bisa diubah per invoice saat diterbitkan.
    'setup_fee' => (int) env('BILLING_SETUP_FEE', 7000000),
    'setup_fee_description' => env('BILLING_SETUP_FEE_DESCRIPTION', 'Implementasi & Kustomisasi (bulan pertama, remote)'),

    // Kontrak yang berakhir dalam sekian hari muncul di Ringkasan Pemilik.
    'contract_warn_days' => (int) env('BILLING_CONTRACT_WARN_DAYS', 45),

    // Peringatan pemakaian mulai di persentase ini dari batas paket.
    'warn_percent' => (int) env('BILLING_WARN_PERCENT', 80),

    // Batas yang benar-benar menolak penambahan baru. Pesanan sengaja tidak
    // termasuk: pesanan tidak pernah ditolak, hanya diberi peringatan.
    'hard_limits' => ['stores', 'users', 'skus'],

    // Pajak di invoice. Mati sampai Ega memutuskan (mis. PPN).
    'tax' => [
        'enabled' => (bool) env('BILLING_TAX_ENABLED', false),
        'label' => env('BILLING_TAX_LABEL', 'PPN'),
        'rate' => (float) env('BILLING_TAX_RATE', 0),
    ],

    // Penerbit invoice. Kosong sampai Ega menentukan badan usahanya.
    'seller' => [
        'name' => env('BILLING_SELLER_NAME', 'Paketpas'),
        'address' => env('BILLING_SELLER_ADDRESS'),
        'tax_id' => env('BILLING_SELLER_TAX_ID'),
        'email' => env('BILLING_SELLER_EMAIL'),
    ],

    // Nomor invoice: PREFIX/TAHUN/BULAN/00001, urut per tahun.
    'invoice_prefix' => env('BILLING_INVOICE_PREFIX', 'INV-PKP'),

    // Gateway pembayaran aktif. Untuk sekarang hanya transfer manual yang
    // dikonfirmasi admin platform. Gateway sungguhan: tambah kelas yang
    // memenuhi App\Billing\Gateways\PaymentGateway lalu daftarkan di sini.
    'gateway' => env('BILLING_GATEWAY', 'manual'),

    'gateways' => [
        'manual' => ManualTransferGateway::class,
        'fake' => FakeGateway::class,
    ],

    // Rekening tujuan transfer manual. Kosong sampai Ega mengisinya.
    'manual' => [
        'bank_name' => env('BILLING_BANK_NAME'),
        'account_number' => env('BILLING_BANK_ACCOUNT_NUMBER'),
        'account_name' => env('BILLING_BANK_ACCOUNT_NAME'),
    ],
];
