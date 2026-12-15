<?php

namespace App\Billing\Gateways;

use App\Billing\Payments;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;

/**
 * Gateway pura-pura untuk tes: membuat transaksi dan menerima "webhook"
 * buatan sendiri. Menolak berjalan di luar lingkungan testing, supaya
 * BILLING_GATEWAY=fake di server tidak pernah membuat invoice lunas.
 */
class FakeGateway implements PaymentGateway
{
    public function __construct()
    {
        if (! app()->environment('testing')) {
            throw new LogicException('Gateway fake hanya untuk tes.');
        }
    }

    public function key(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Gateway uji';
    }

    public function instructions(Invoice $invoice): array
    {
        return ['title' => 'Gateway uji', 'lines' => ['Bayar lewat gateway uji.'], 'ready' => true];
    }

    public function fields(): array
    {
        return [];
    }

    public function initiate(Invoice $invoice, array $input, ?User $user): PaymentAttempt
    {
        $payment = new Payment([
            'invoice_id' => $invoice->id,
            'gateway' => $this->key(),
            'amount' => $invoice->total,
            'external_id' => 'fake_'.Str::random(12),
            'submitted_by' => $user?->id,
        ]);
        $payment->status = Payment::PENDING;
        $payment->save();

        return new PaymentAttempt($payment, 'https://gateway.test/pay/'.$payment->external_id);
    }

    public function handleWebhook(Request $request): ?Payment
    {
        if (! hash_equals('fake-secret', (string) $request->header('X-Fake-Signature'))) {
            abort(401);
        }

        $payment = TenantContext::current()->withoutTenancy(fn () => Payment::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('gateway', $this->key())
            ->where('external_id', (string) $request->input('id'))
            ->first());

        if ($payment === null) {
            return null;
        }

        return $request->input('status') === 'paid'
            ? app(Payments::class)->confirm($payment, null, 'Lunas lewat gateway uji')
            : app(Payments::class)->reject($payment, null, 'Gagal di gateway uji');
    }

    public function requiresManualReview(): bool
    {
        return false;
    }
}
