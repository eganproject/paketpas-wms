<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Billing\Payments;
use App\Billing\SubscriptionManager;
use App\Billing\UsageMeter;
use App\Http\Controllers\Admin\BillingController as TenantBillingController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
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
        ] + (NextFrontendResponses::wantsNext($request)
            // Blade membaca config ini langsung di view.
            ? ['schedulerEnabled' => (bool) config('billing.scheduler_enabled')]
            : []));
    }

    public function startTrial(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $data = $this->planInput($request);

        return $this->attempt(fn () => $manager->startTrial($tenant, $data['plan'], $data['cycle'], $request->user()),
            "Uji coba {$tenant->name} dimulai.");
    }

    public function changePlan(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $data = $this->planInput($request);
        $subscription = $this->subscriptionOf($tenant);

        return $this->attempt(fn () => $manager->changePlan($subscription, $data['plan'], $data['cycle'], $request->user()),
            "Paket {$tenant->name} diganti ke {$data['plan']->name}.");
    }

    public function cancel(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(['period_end', 'now', 'undo'])]]);
        $subscription = $this->subscriptionOf($tenant);

        if ($data['mode'] === 'now' && ! $request->boolean('confirm')) {
            return back()->withErrors(['confirm' => 'Konfirmasi dulu sebelum menghentikan sekarang.']);
        }

        return $this->attempt(fn () => match ($data['mode']) {
            'period_end' => $manager->cancelAtPeriodEnd($subscription, $request->user()),
            'undo' => $manager->undoCancel($subscription, $request->user()),
            'now' => $manager->cancelNow($subscription, $request->user()),
        }, match ($data['mode']) {
            'period_end' => "{$tenant->name} berhenti di akhir periode.",
            'undo' => "Jadwal berhenti {$tenant->name} dibatalkan.",
            'now' => "Langganan {$tenant->name} dihentikan. Data tetap ada, hanya bisa dilihat.",
        });
    }

    public function reactivate(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $subscription = $this->subscriptionOf($tenant);

        return $this->attempt(fn () => $manager->reactivate($subscription, $request->user()),
            "Invoice baru untuk {$tenant->name} diterbitkan. Akses penuh kembali setelah dibayar.");
    }

    public function confirmPayment(Request $request, int $payment, Payments $payments): RedirectResponse
    {
        $payment = $this->find(Payment::class, $payment);
        $note = $request->validate(['review_note' => ['nullable', 'string', 'max:500']])['review_note'] ?? null;

        return $this->attempt(fn () => $payments->confirm($payment, $request->user(), $note), 'Pembayaran dikonfirmasi, invoice lunas.');
    }

    public function rejectPayment(Request $request, int $payment, Payments $payments): RedirectResponse
    {
        $payment = $this->find(Payment::class, $payment);
        $note = $request->validate(['review_note' => ['required', 'string', 'max:500']])['review_note'];

        return $this->attempt(fn () => $payments->reject($payment, $request->user(), $note), 'Konfirmasi transfer ditolak.');
    }

    public function recordPayment(Request $request, int $invoice, Payments $payments): RedirectResponse
    {
        $invoice = $this->find(Invoice::class, $invoice);
        $data = $request->validate(['reference' => ['required', 'string', 'max:120']]);

        return $this->attempt(fn () => $payments->recordManual($invoice, $data['reference'], $request->user()),
            "Pembayaran {$invoice->number} dicatat, invoice lunas.");
    }

    public function voidInvoice(int $invoice, SubscriptionManager $manager): RedirectResponse
    {
        $invoice = $this->find(Invoice::class, $invoice);

        return $this->attempt(fn () => $manager->void($invoice, 'Dibatalkan admin platform'), "Invoice {$invoice->number} dibatalkan.");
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

    private function attempt(callable $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (LogicException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }
}
