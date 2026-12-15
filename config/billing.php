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
