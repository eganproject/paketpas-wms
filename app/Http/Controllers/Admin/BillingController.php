<?php

namespace App\Http\Controllers\Admin;

use App\Billing\BillingState;
use App\Billing\GatewayManager;
use App\Billing\Payments;
use App\Billing\UsageMeter;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use App\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Halaman Langganan milik klien: paket, pemakaian, invoice (PDF), dan
 * konfirmasi transfer. Semua data dibatasi ke tenant pengguna.
 */
class BillingController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:billing.view', only: ['index', 'invoice']),
            new Middleware('can:billing.pay', only: ['pay']),
        ];
    }

    public function index(TenantContext $context, BillingState $state, UsageMeter $meter, GatewayManager $gateways): View
    {
        $tenantId = $context->require();
        $subscription = $state->subscription($tenantId);

        $invoices = Invoice::query()
            ->with(['payments' => fn ($q) => $q->latest('id')])
            ->latest('issued_at')->latest('id')
            ->limit(24)
            ->get();

        $openInvoice = $invoices->first(fn (Invoice $i) => $i->isOpen());
        $gateway = $gateways->default();
        // Bisa lebih dari satu: tagihan periode dan tagihan sekali bayar
        // (biaya implementasi). Semuanya ditampilkan dengan instruksinya.
        $openInvoices = $invoices->filter(fn (Invoice $i) => $i->isOpen())->sortBy('due_at')->values()
            ->map(fn (Invoice $i) => [
                'invoice' => $i,
                'pending' => $i->payments->firstWhere('status', Payment::PENDING),
                'instructions' => $gateway->instructions($i),
            ]);

        return view('admin.billing.index', [
            'subscription' => $subscription,
            'plan' => $subscription?->plan,
            'usage' => $meter->report($tenantId),
            'invoices' => $invoices,
            'openInvoice' => $openInvoice,
            'openInvoices' => $openInvoices,
            'pendingPayment' => $openInvoice?->payments->firstWhere('status', Payment::PENDING),
            'instructions' => $openInvoice ? $gateway->instructions($openInvoice) : null,
            'gatewayFields' => $gateway->fields(),
            'events' => $subscription
                ? $subscription->events()->latest('id')->limit(10)->get()
                : collect(),
        ]);
    }

    public function invoice(Invoice $invoice): Response
    {
        return self::pdf($invoice);
    }

    public function pay(Request $request, Invoice $invoice, Payments $payments): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if (in_array('reference', app(GatewayManager::class)->default()->fields(), true) && blank($data['reference'] ?? null)) {
            return back()->withErrors(['reference' => 'Isi nomor referensi transfer.'])->withInput();
        }

        $attempt = $payments->submit($invoice, $data, $request->user());

        if ($attempt->redirectUrl !== null) {
            return redirect()->away($attempt->redirectUrl);
        }

        return back()->with('success', "Konfirmasi transfer untuk {$invoice->number} terkirim. Invoice lunas setelah diperiksa admin Paketpas.");
    }

    public static function pdf(Invoice $invoice): Response
    {
        $invoice->loadMissing(['items', 'plan']);

        return Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'cycles' => Subscription::CYCLES,
        ])->setPaper('a4')->download($invoice->fileName());
    }
}
