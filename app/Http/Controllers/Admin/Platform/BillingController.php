<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Billing\InvoiceIssuer;
use App\Billing\Payments;
use App\Billing\SubscriptionManager;
use App\Billing\UsageMeter;
use App\Http\Controllers\Admin\BillingController as TenantBillingController;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Platform\PlatformAudit;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use LogicException;

/**
 * Tagihan semua klien, khusus admin platform: mulai uji coba, ganti paket,
 * hentikan, konfirmasi transfer, batalkan invoice. Hanya data tagihan yang
 * dibuka lintas tenant, bukan data operasional klien.
 */
class BillingController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:platform.billing')];
    }

    public function index(Request $request, TenantContext $context, UsageMeter $meter): View
    {
        [$tenants, $pending, $open] = $context->withoutTenancy(fn () => [
            Tenant::query()->orderBy('id')->get(),
            Payment::query()->withoutGlobalScope(TenantScope::class)
                ->with(['invoice' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)])
                ->where('status', Payment::PENDING)->oldest('id')->get(),
            Invoice::query()->withoutGlobalScope(TenantScope::class)
                ->where('status', Invoice::OPEN)->orderBy('due_at')->limit(100)->get(),
        ]);

        $subscriptions = $context->withoutTenancy(fn () => Subscription::query()
            ->withoutGlobalScope(TenantScope::class)->with('plan')->get()->keyBy('tenant_id'));

        return view('admin.platform.billing.index', [
            'tenants' => $tenants,
            'subscriptions' => $subscriptions,
            'warnings' => $subscriptions->map(fn (Subscription $s) => $meter->warnings((int) $s->tenant_id)),
            'pending' => $pending,
            'openInvoices' => $open,
            'plans' => Plan::query()->orderBy('sort_order')->orderBy('id')->get(),
            'tenantNames' => $tenants->pluck('name', 'id'),
        ] + (['schedulerEnabled' => (bool) config('billing.scheduler_enabled')]));
    }

    public function startTrial(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $data = $this->planInput($request);

        return $this->attempt(fn () => $manager->startTrial($tenant, $data['plan'], $data['cycle'], $request->user()),
            "Uji coba {$tenant->name} dimulai.", $tenant, 'billing.trial', "Mulai uji coba paket {$data['plan']->name}");
    }

    public function changePlan(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $data = $this->planInput($request);
        $subscription = $this->subscriptionOf($tenant);

        $old = $subscription->plan?->name;

        return $this->attempt(fn () => $manager->changePlan($subscription, $data['plan'], $data['cycle'], $request->user()),
            "Paket {$tenant->name} diganti ke {$data['plan']->name}.", $tenant, 'billing.plan',
            "Paket diganti {$old} -> {$data['plan']->name} (".Subscription::CYCLES[$data['cycle']].')');
    }

    public function cancel(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(['period_end', 'now', 'undo'])]]);
        $subscription = $this->subscriptionOf($tenant);

        if ($data['mode'] === 'now' && ! $request->boolean('confirm')) {
            return back()->withErrors(['confirm' => 'Konfirmasi dulu sebelum menghentikan sekarang.']);
        }

        // Kontrak sewa minimal: berhenti sebelum kontrak selesai harus
        // disengaja (mis. klien sudah membayar sisa kontrak / ada kesepakatan).
        if ($data['mode'] !== 'undo' && $this->stopsBeforeContractEnds($tenant, $subscription, $data['mode']) && ! $request->boolean('confirm_early')) {
            return back()->withErrors(['confirm_early' => sprintf(
                'Kontrak minimal %d bulan %s baru selesai %s. Centang "Tetap hentikan sebelum kontrak selesai" bila memang disepakati.',
                $tenant->contractMonths(), $tenant->name, $tenant->contractEndsOn()->translatedFormat('j F Y'),
            )]);
        }

        return $this->attempt(fn () => match ($data['mode']) {
            'period_end' => $manager->cancelAtPeriodEnd($subscription, $request->user()),
            'undo' => $manager->undoCancel($subscription, $request->user()),
            'now' => $manager->cancelNow($subscription, $request->user()),
        }, match ($data['mode']) {
            'period_end' => "{$tenant->name} berhenti di akhir periode.",
            'undo' => "Jadwal berhenti {$tenant->name} dibatalkan.",
            'now' => "Langganan {$tenant->name} dihentikan. Data tetap ada, hanya bisa dilihat.",
        }, $tenant, 'billing.cancel.'.$data['mode'], match ($data['mode']) {
            'period_end' => 'Dijadwalkan berhenti di akhir periode',
            'undo' => 'Jadwal berhenti dibatalkan',
            'now' => 'Langganan dihentikan sekarang (hanya baca)',
        }.($request->boolean('confirm_early') && $data['mode'] !== 'undo' ? ', sebelum kontrak minimal selesai' : ''));
    }

    public function reactivate(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $subscription = $this->subscriptionOf($tenant);

        return $this->attempt(fn () => $manager->reactivate($subscription, $request->user()),
            "Invoice baru untuk {$tenant->name} diterbitkan. Akses penuh kembali setelah dibayar.", $tenant, 'billing.reactivate', 'Diaktifkan lagi, invoice baru diterbitkan');
    }

    /**
     * Invoice sekali bayar, mis. Implementasi & Kustomisasi bulan pertama.
     * Dibayar lewat alur yang sama (transfer + konfirmasi), tetapi tidak
     * pernah mengubah status langganan.
     */
    public function oneTimeInvoice(Request $request, Tenant $tenant, InvoiceIssuer $issuer): RedirectResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'due_in_days' => ['nullable', 'integer', 'min:0', 'max:90'],
        ]);

        $subscription = TenantContext::current()->run($tenant->id, fn () => Subscription::query()->first());

        if ($subscription === null) {
            return back()->withErrors(['amount' => "{$tenant->name} belum punya langganan. Mulai uji coba atau pilih paket dulu."]);
        }

        $dueAt = now()->startOfSecond()->addDays((int) ($data['due_in_days'] ?? config('billing.grace_days', 7)));
        $invoice = $issuer->issueOneTime($subscription, $data['description'], (int) $data['amount'], $dueAt);
        PlatformAudit::record($tenant, 'billing.one_time_invoice', "Invoice sekali bayar {$invoice->number}: {$data['description']}", [
            'amount' => [null, (int) $data['amount']],
        ]);

        return back()->with('success', "Invoice {$invoice->number} untuk {$tenant->name} diterbitkan.");
    }

    public function confirmPayment(Request $request, int $payment, Payments $payments): RedirectResponse
    {
        $payment = $this->find(Payment::class, $payment);
        $note = $request->validate(['review_note' => ['nullable', 'string', 'max:500']])['review_note'] ?? null;

        return $this->attempt(fn () => $payments->confirm($payment, $request->user(), $note), 'Pembayaran dikonfirmasi, invoice lunas.',
            (int) $payment->tenant_id, 'billing.payment.confirmed', 'Transfer dikonfirmasi (ref. '.($payment->reference ?: '-').')');
    }

    public function rejectPayment(Request $request, int $payment, Payments $payments): RedirectResponse
    {
        $payment = $this->find(Payment::class, $payment);
        $note = $request->validate(['review_note' => ['required', 'string', 'max:500']])['review_note'];

        return $this->attempt(fn () => $payments->reject($payment, $request->user(), $note), 'Konfirmasi transfer ditolak.',
            (int) $payment->tenant_id, 'billing.payment.rejected', "Konfirmasi transfer ditolak: {$note}");
    }

    public function recordPayment(Request $request, int $invoice, Payments $payments): RedirectResponse
    {
        $invoice = $this->find(Invoice::class, $invoice);
        $data = $request->validate(['reference' => ['required', 'string', 'max:120']]);

        return $this->attempt(fn () => $payments->recordManual($invoice, $data['reference'], $request->user()),
            "Pembayaran {$invoice->number} dicatat, invoice lunas.", (int) $invoice->tenant_id, 'billing.payment.recorded',
            "Pembayaran {$invoice->number} dicatat (ref. {$data['reference']})");
    }

    public function voidInvoice(int $invoice, SubscriptionManager $manager): RedirectResponse
    {
        $invoice = $this->find(Invoice::class, $invoice);

        return $this->attempt(fn () => $manager->void($invoice, 'Dibatalkan admin platform'), "Invoice {$invoice->number} dibatalkan.",
            (int) $invoice->tenant_id, 'billing.invoice.void', "Invoice {$invoice->number} dibatalkan");
    }

    public function invoicePdf(int $invoice, TenantContext $context): Response
    {
        $invoice = $this->find(Invoice::class, $invoice);

        return $context->run((int) $invoice->tenant_id, fn () => TenantBillingController::pdf($invoice));
    }

    /** @return array{plan: Plan, cycle: string} */
    private function planInput(Request $request): array
    {
        $data = $request->validate([
            'plan_id' => ['required', Rule::exists('plans', 'id')],
            'billing_cycle' => ['required', Rule::in(array_keys(Subscription::CYCLES))],
        ]);

        return ['plan' => Plan::query()->findOrFail($data['plan_id']), 'cycle' => $data['billing_cycle']];
    }

    private function subscriptionOf(Tenant $tenant): Subscription
    {
        return TenantContext::current()->run($tenant->id, fn () => Subscription::query()->firstOrFail());
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function find(string $class, int $id): Model
    {
        return TenantContext::current()->withoutTenancy(fn () => $class::query()
            ->withoutGlobalScope(TenantScope::class)->findOrFail($id));
    }

    /** Berhenti (sekarang / akhir periode) jatuh sebelum kontrak minimal selesai. */
    private function stopsBeforeContractEnds(Tenant $tenant, Subscription $subscription, string $mode): bool
    {
        $end = $tenant->contractEndsOn();

        if ($end === null) {
            return false;
        }

        $stopAt = $mode === 'now' ? now() : ($subscription->paidThrough() ?? now());

        return $stopAt->lt($end);
    }

    private function attempt(callable $action, string $message, Tenant|int|null $tenant = null, ?string $auditAction = null, ?string $auditText = null): RedirectResponse
    {
        try {
            $action();
        } catch (LogicException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($auditAction !== null) {
            PlatformAudit::record($tenant, $auditAction, $auditText ?? $message);
        }

        return back()->with('success', $message);
    }
}
