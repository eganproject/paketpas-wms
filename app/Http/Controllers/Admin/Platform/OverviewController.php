<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Ringkasan Pemilik: satu layar untuk pemilik Paketpas. Pendapatan bulanan
 * berulang (MRR), status klien, kontrak yang hampir habis, uji coba yang
 * hampir selesai, tunggakan, klien yang jarang dipakai, dan riwayat terbaru.
 * Hanya angka tagihan dan jumlah, tidak pernah data operasional klien.
 */
class OverviewController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:platform.tenants')];
    }

    public function index(TenantContext $context): View
    {
        $now = now();
        // Tenant tempat admin platform sendiri berada (milik Paketpas) bukan
        // klien: tidak dihitung di angka klien dan daftar perhatian.
        $ownTenantId = request()->user()?->tenant_id;
        $warnDays = (int) config('billing.contract_warn_days', 45);

        [$tenants, $subscriptions, $lastLogins, $openInvoices, $pendingPayments, $paid] = $context->withoutTenancy(fn () => [
            Tenant::query()->when($ownTenantId, fn ($q) => $q->whereKeyNot($ownTenantId))->orderBy('name')->get(),
            Subscription::query()->withoutGlobalScope(TenantScope::class)->with('plan')->get()->keyBy('tenant_id'),
            User::query()->withoutGlobalScope(TenantScope::class)->whereNotNull('tenant_id')
                ->selectRaw('tenant_id, max(last_login_at) as last_login_at')->groupBy('tenant_id')
                ->pluck('last_login_at', 'tenant_id'),
            Invoice::query()->withoutGlobalScope(TenantScope::class)->where('status', Invoice::OPEN)
                ->get(['id', 'tenant_id', 'number', 'kind', 'total', 'due_at']),
            Payment::query()->withoutGlobalScope(TenantScope::class)->where('status', Payment::PENDING)->count(),
            Payment::query()->withoutGlobalScope(TenantScope::class)->where('status', Payment::CONFIRMED)
                ->where('reviewed_at', '>=', $now->copy()->startOfMonth()->subMonthsNoOverflow(5))
                ->get(['amount', 'reviewed_at']),
        ]);

        $statusCounts = array_fill_keys(Subscription::STATUSES, 0);
        $mrr = 0;

        // toBase(): except() di koleksi Eloquent menyaring berdasar id model, bukan kunci.
        $subscriptions = $subscriptions->toBase()->except([$ownTenantId]);

        foreach ($subscriptions as $sub) {
            $statusCounts[$sub->status] = ($statusCounts[$sub->status] ?? 0) + 1;

            // MRR: langganan berbayar yang berjalan (aktif atau menunggak).
            if (in_array($sub->status, [Subscription::ACTIVE, Subscription::PAST_DUE], true) && $sub->plan) {
                $mrr += $sub->billing_cycle === Subscription::CYCLE_YEARLY
                    ? intdiv((int) $sub->plan->price_yearly, 12)
                    : (int) $sub->plan->price_monthly;
            }
        }

        $revenue = [];

        for ($i = 5; $i >= 0; $i--) {
            $start = $now->copy()->startOfMonth()->subMonthsNoOverflow($i);
            $end = $start->copy()->addMonthNoOverflow();
            $revenue[] = [
                'month' => $start->format('Y-m'),
                'label' => $start->translatedFormat('M Y'),
                'amount' => (int) $paid->filter(fn (Payment $p) => $p->reviewed_at->gte($start) && $p->reviewed_at->lt($end))->sum('amount'),
            ];
        }

        $row = function (Tenant $tenant) use ($subscriptions, $lastLogins): array {
            /** @var Subscription|null $sub */
            $sub = $subscriptions->get($tenant->id);
            $last = $lastLogins->get($tenant->id);

            return [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'is_active' => $tenant->is_active,
                'plan' => $sub?->plan?->name,
                'status' => $sub?->status,
                'status_label' => $sub?->statusLabel(),
                'paid_through' => $sub?->paidThrough()?->toIso8601String(),
                'trial_ends_at' => $sub?->trial_ends_at?->toIso8601String(),
                'contract_ends_on' => $tenant->contractEndsOn()?->toDateString(),
                'last_login_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
                'contact_name' => $tenant->contact_name,
                'contact_phone' => $tenant->contact_phone,
            ];
        };

        $contractsEnding = $tenants->filter(function (Tenant $t) use ($now, $warnDays, $subscriptions) {
            $end = $t->contractEndsOn();
            $sub = $subscriptions->get($t->id);

            return $end !== null && $end->gte($now->copy()->startOfDay()) && $end->lte($now->copy()->addDays($warnDays))
                && $sub !== null && $sub->status !== Subscription::CANCELLED;
        })->sortBy(fn (Tenant $t) => $t->contractEndsOn())->values()->map($row);

        $trialsEnding = $tenants->filter(function (Tenant $t) use ($subscriptions, $now) {
            $sub = $subscriptions->get($t->id);

            return $sub?->status === Subscription::TRIALING && $sub->trial_ends_at?->lte($now->copy()->addDays(7));
        })->values()->map($row);

        $overdue = $tenants->filter(fn (Tenant $t) => in_array($subscriptions->get($t->id)?->status, [Subscription::PAST_DUE, Subscription::SUSPENDED], true))
            ->values()->map($row);

        // Klien berlangganan yang tidak ada login sama sekali 14 hari terakhir:
        // tanda awal klien akan berhenti.
        $quiet = $tenants->filter(function (Tenant $t) use ($subscriptions, $lastLogins, $now) {
            $sub = $subscriptions->get($t->id);
            $last = $lastLogins->get($t->id);

            return $t->is_active && in_array($sub?->status, [Subscription::ACTIVE, Subscription::TRIALING], true)
                && ($last === null || Carbon::parse($last)->lt($now->copy()->subDays(14)));
        })->values()->map($row);

        $modules = app(ModuleAccess::class);
        $moduleUsage = collect(ModuleAccess::catalog())->map(fn (array $module) => $module + [
            'tenants' => $tenants->filter(fn (Tenant $t) => $t->is_active && $modules->enabled($t->id, $module['code']))->count(),
        ])->values();

        return view('admin.platform.overview', [
            'stats' => [
                'tenants' => $tenants->count(),
                'active_tenants' => $tenants->where('is_active', true)->count(),
                'without_subscription' => $tenants->filter(fn (Tenant $t) => ! $subscriptions->has($t->id))->count(),
                'mrr' => $mrr,
                'arr' => $mrr * 12,
                'open_invoices' => $openInvoices->count(),
                'open_total' => (int) $openInvoices->sum('total'),
                'overdue_total' => (int) $openInvoices->filter(fn (Invoice $i) => $i->due_at->lt($now))->sum('total'),
                'pending_payments' => $pendingPayments,
                'revenue_this_month' => end($revenue)['amount'],
                'new_this_month' => $tenants->filter(fn (Tenant $t) => $t->created_at?->gte($now->copy()->startOfMonth()))->count(),
            ],
            'statusCounts' => $statusCounts,
            'statusLabels' => Subscription::STATUS_LABELS,
            'revenue' => $revenue,
            'contractsEnding' => $contractsEnding,
            'trialsEnding' => $trialsEnding,
            'overdue' => $overdue,
            'quiet' => $quiet,
            'moduleUsage' => $moduleUsage,
            'recent' => PlatformAuditLog::query()->with('tenant:id,name')->latest('id')->limit(15)->get(),
            'contractWarnDays' => $warnDays,
        ]);
    }
}
