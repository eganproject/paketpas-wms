<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsPayouts;
use App\Channels\SettlementReconciler;
use App\Http\Controllers\Controller;
use App\Jobs\Channels\PullChannelPayouts;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ChannelPayout;
use App\Models\MarketplaceClaim;
use App\Services\TableExport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Rekonsiliasi dana marketplace (modul settlement_recon). Lihat
 * docs/REKONSILIASI-DANA.md. Angka penjualan per pesanan = data omzet:
 * butuh izin fields.selling_price juga.
 */
class SettlementController extends Controller implements HasMiddleware
{
    public function __construct(private readonly SettlementReconciler $reconciler) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:settlements.view'),
            new Middleware('can:fields.selling_price'),
            new Middleware('can:settlements.update', only: ['resolve', 'pull']),
        ];
    }

    public function index(Request $request): View
    {
        [$from, $to, $filters] = $this->filters($request);
        $query = $this->reconciler->whereState($this->reconciler->query($from, $to, $filters['account'] ?? null), $filters['state'] ?? null);

        $orders = $query
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('external_order_id', trim($term))->orWhere('tracking_number', trim($term))))
            ->with('account:id,name,channel')
            ->orderByRaw('CASE WHEN recon_resolved_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $orders->getCollection()->each->makeHidden(['buyer_name', 'finance_breakdown']);
        $accounts = ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel', 'settings']);
        $summary = $this->reconciler->summary($from, $to, $filters['account'] ?? null);
        $names = $accounts->pluck('name', 'id');

        return view('admin.channels.settlements', [
            'orders' => $orders,
            'summary' => $summary + [
                'by_account' => collect($summary['accounts'])->map(fn ($a) => $a + ['name' => $names[$a['account_id']] ?? '-'])->sortBy('name')->values(),
            ],
            'stateLabels' => SettlementReconciler::STATES,
            'accounts' => $accounts->map(fn (ChannelAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'channel' => $a->channel,
                'payouts_synced_until' => is_numeric($ts = $a->setting(PullChannelPayouts::CURSOR_KEY))
                    ? CarbonImmutable::createFromTimestamp((int) $ts)->toIso8601String()
                    : null,
            ])->values(),
            'orphans' => ChannelPayout::query()->whereNull('channel_order_id')->count(),
            'from' => $from->toDateString(),
            'to' => $to->subDay()->toDateString(),
            'lateDays' => (int) config('channels.payouts.late_days', 14),
            'canUpdate' => (bool) $request->user()?->can('settlements.update'),
            // Klaim retur & barang hilang per pesanan (modul marketplace_claims).
            'claims' => $request->user()?->can('claims.view')
                ? MarketplaceClaim::query()->whereIn('channel_order_id', $orders->getCollection()->pluck('id'))
                    ->get(['id', 'code', 'status', 'channel_order_id', 'received_amount'])
                    ->groupBy('channel_order_id')
                    ->map(fn ($claims) => $claims->map(fn (MarketplaceClaim $c) => [
                        'id' => $c->id, 'code' => $c->code, 'status' => $c->status,
                        'status_label' => MarketplaceClaim::STATUSES[$c->status] ?? $c->status,
                    ])->values())
                : (object) [],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$from, $to, $filters] = $this->filters($request);
        $rows = $this->reconciler->whereState($this->reconciler->query($from, $to, $filters['account'] ?? null), $filters['state'] ?? null)
            ->with('account:id,name')
            ->orderBy('ordered_at')
            ->limit(20000)
            ->get();

        return TableExport::make('Rekonsiliasi Dana Marketplace')
            ->note('Periode pesanan '.$from->format('d/m/Y').' - '.$to->subDay()->format('d/m/Y').', dicetak '.now()->format('d/m/Y H:i'))
            ->sheet('Rekonsiliasi', [
                ['Pesanan', 'text'],
                ['Toko', 'text'],
                ['Tanggal Pesanan', 'text'],
                ['Status Pesanan', 'text'],
                ['Penjualan', 'sum'],
                ['Dana Seharusnya', 'sum'],
                ['Dana Cair', 'sum'],
                ['Selisih', 'sum'],
                ['Tanggal Cair', 'text'],
                ['Keadaan', 'text'],
                ['Catatan', 'text'],
            ], $rows->map(fn (ChannelOrder $o) => [
                $o->external_order_id,
                $o->account?->name,
                $o->ordered_at?->format('Y-m-d H:i'),
                $o->status,
                (float) $o->total_amount,
                $o->settlement_amount === null ? null : (float) $o->settlement_amount,
                $o->payout_amount === null ? null : (float) $o->payout_amount,
                $o->payout_amount !== null && $o->settlement_amount !== null ? round((float) $o->payout_amount - (float) $o->settlement_amount, 2) : null,
                $o->payout_released_at?->format('Y-m-d'),
                SettlementReconciler::STATES[$o->recon_state] ?? $o->recon_state,
                $o->recon_note,
            ]))
            ->download('rekonsiliasi-dana-'.$from->toDateString().'.xlsx');
    }

    public function resolve(Request $request, ChannelOrder $order): RedirectResponse
    {
        $data = $request->validate([
            'resolved' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $order->forceFill([
            'recon_resolved_at' => $data['resolved'] ? now() : null,
            'recon_resolved_by' => $data['resolved'] ? $request->user()?->id : null,
            'recon_note' => $data['note'] ?? $order->recon_note,
        ])->save();

        return back()->with('success', $data['resolved'] ? "Pesanan {$order->external_order_id} ditandai sudah diperiksa." : "Tanda diperiksa {$order->external_order_id} dibuka lagi.");
    }

    public function pull(ChannelRegistry $registry): RedirectResponse
    {
        $tenantId = (int) TenantContext::current()->id();
        $count = 0;

        foreach (ChannelAccount::query()->get() as $account) {
            if ($account->isUsable() && $registry->has($account->channel) && $registry->for($account->channel) instanceof SupportsPayouts) {
                PullChannelPayouts::dispatch($tenantId, $account->id, 'manual');
                $count++;
            }
        }

        return back()->with($count ? 'success' : 'error', $count
            ? "Tarik dana pencairan diantrekan untuk {$count} toko. Muat ulang halaman ini beberapa menit lagi."
            : 'Belum ada toko tersambung yang mendukung data pencairan.');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: array<string, mixed>} [dari, sampai (eksklusif), saringan] */
    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'account' => ['nullable', 'integer'],
            'state' => ['nullable', Rule::in([...array_keys(SettlementReconciler::STATES), 'problems'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'])->startOfDay()->addDay() : CarbonImmutable::today()->addDay();
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'])->startOfDay() : $to->subDays(60);

        if ($from->gte($to)) {
            [$from, $to] = [$to->subDay(), $from->addDay()];
        }

        return [$from, $to, $filters];
    }
}
