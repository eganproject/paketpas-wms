<?php

namespace App\Billing;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alur pembayaran invoice, apa pun gatewaynya. Invoice hanya lunas lewat
 * confirm() di sini.
 */
class Payments
{
    public function __construct(
        private readonly GatewayManager $gateways,
        private readonly SubscriptionManager $subscriptions,
    ) {
    }

    public function submit(Invoice $invoice, array $input, ?User $user): Gateways\PaymentAttempt
    {
        if (! $invoice->isOpen()) {
            throw ValidationException::withMessages(['invoice' => 'Invoice ini sudah tidak menunggu pembayaran.']);
        }

        if ($invoice->payments()->where('status', Payment::PENDING)->exists()) {
            throw ValidationException::withMessages(['invoice' => 'Konfirmasi pembayaran untuk invoice ini sedang diperiksa.']);
        }

        return TenantContext::current()->run((int) $invoice->tenant_id,
            fn () => $this->gateways->default()->initiate($invoice, $input, $user));
    }

    /** Pembayaran diterima: invoice lunas dan langganan aktif lagi. */
    public function confirm(Payment $payment, ?User $reviewer, ?string $note = null): Payment
    {
        return TenantContext::current()->run((int) $payment->tenant_id, function () use ($payment, $reviewer, $note) {
            return DB::transaction(function () use ($payment, $reviewer, $note) {
                $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

                if ($payment->status !== Payment::PENDING) {
                    throw ValidationException::withMessages(['payment' => 'Pembayaran ini sudah diproses.']);
                }

                $invoice = $payment->invoice()->firstOrFail();

                if (! $invoice->isOpen()) {
                    throw ValidationException::withMessages(['payment' => "Invoice {$invoice->number} sudah tidak terbuka."]);
                }

                $this->review($payment, Payment::CONFIRMED, $reviewer, $note);
                $this->subscriptions->invoicePaid($invoice, $reviewer);

                return $payment;
            });
        });
    }

    public function reject(Payment $payment, ?User $reviewer, ?string $note = null): Payment
    {
        return TenantContext::current()->run((int) $payment->tenant_id, function () use ($payment, $reviewer, $note) {
            if ($payment->status !== Payment::PENDING) {
                throw ValidationException::withMessages(['payment' => 'Pembayaran ini sudah diproses.']);
            }

            return $this->review($payment, Payment::REJECTED, $reviewer, $note);
        });
    }

    /**
     * Admin platform mencatat transfer yang sudah masuk walau klien belum
     * mengisi konfirmasi, lalu langsung mengonfirmasinya.
     */
    public function recordManual(Invoice $invoice, string $reference, User $reviewer): Payment
    {
        return TenantContext::current()->run((int) $invoice->tenant_id, function () use ($invoice, $reference, $reviewer) {
            if (! $invoice->isOpen()) {
                throw ValidationException::withMessages(['invoice' => 'Invoice ini sudah tidak terbuka.']);
            }

            $payment = new Payment([
                'invoice_id' => $invoice->id,
                'gateway' => 'manual',
                'amount' => $invoice->total,
                'reference' => $reference,
            ]);
            $payment->status = Payment::PENDING;
            $payment->save();

            return $this->confirm($payment, $reviewer, 'Dicatat admin platform');
        });
    }

    private function review(Payment $payment, string $status, ?User $reviewer, ?string $note): Payment
    {
        $payment->forceFill([
            'status' => $status,
            'reviewed_by' => $reviewer?->id,
            'review_note' => $note === null ? null : mb_substr($note, 0, 500),
            'reviewed_at' => now(),
        ])->save();

        return $payment;
    }
}
