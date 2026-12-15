<?php

namespace App\Billing;

use RuntimeException;

/** Penulisan ditolak karena langganan tenant ditangguhkan atau berhenti. */
class TenantReadOnly extends RuntimeException
{
    public const MESSAGE = 'Langganan sedang ditangguhkan atau berhenti, jadi data hanya bisa dilihat. Selesaikan tagihan di halaman Langganan untuk membuka kembali. Data Anda tetap aman.';
}
