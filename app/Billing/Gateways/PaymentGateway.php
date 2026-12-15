<?php

namespace App\Billing\Gateways;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Titik sambung gateway pembayaran.
 *
 * Gateway sungguhan kelak (mis. Midtrans, Xendit) cukup memenuhi kontrak
 * ini, didaftarkan di config/billing.php ("gateways"), lalu dipilih lewat
 * BILLING_GATEWAY. Kunci API-nya dibaca dari .env, tidak pernah dari kode.
 * Pembayaran yang lunas selalu diteruskan ke Payments::confirm(), jadi
 * aturan langganan tidak ikut berubah.
 */
interface PaymentGateway
{
    public function key(): string;

    public function label(): string;

    /**
     * Petunjuk bayar yang ditampilkan ke klien untuk invoice ini.
     *
     * @return array{title: string, lines: list<string>, ready: bool}
     */
    public function instructions(Invoice $invoice): array;

    /** Field yang diminta dari klien saat menekan "Bayar". */
    public function fields(): array;

    /**
     * Klien memulai pembayaran. Transfer manual: mencatat konfirmasi
     * transfer. Gateway otomatis: membuat transaksi lalu mengembalikan
     * alamat halaman bayar (redirectUrl).
     */
    public function initiate(Invoice $invoice, array $input, ?User $user): PaymentAttempt;

    /**
     * Pemberitahuan dari gateway (webhook). WAJIB memeriksa tanda tangan
     * gateway sebelum mempercayai isinya. Mengembalikan pembayaran yang
     * berubah, atau null bila tidak dikenal.
     */
    public function handleWebhook(Request $request): ?Payment;

    /** true bila pembayaran harus dikonfirmasi admin platform. */
    public function requiresManualReview(): bool;
}
