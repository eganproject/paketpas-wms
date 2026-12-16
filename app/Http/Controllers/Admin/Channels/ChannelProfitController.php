<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\OrderProfitCalculator;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Laba per pesanan marketplace dan ringkasannya per toko. HPP dan laba
 * hanya tampil untuk peran yang punya izin prices.view_cost.
 */
class ChannelProfitController extends Controller implements HasMiddleware
{
    private const MAX_AMOUNT = 1000000000000;

    public function __construct(private readonly OrderProfitCalculator $profits) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:channels.view', only: ['index', 'show']),
            new Middleware('can:channels.update', only: ['update']),
        ];
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'account' => ['nullable', 'integer'],
        ]);

        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'])->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'])->startOfDay() : $to->subDays(29)->startOfDay();
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }

        $query = fn (): Builder => ChannelOrder::query()
            ->whereIn('status', OrderProfitCalculator::COUNTED_STATUSES)
            ->whereBetween('ordered_at', [$from, $to])
            ->when($filters['account'] ?? null, fn (Builder $q, $id) => $q->where('channel_account_id', $id));

        $canViewCost = (bool) $request->user()?->can('prices.view_cost');
        $total = $this->emptyTotals();
        $byAccount = [];

        $query()->with(['items', 'account:id,name,channel'])->orderBy('id')->chunk(500, function ($orders) use (&$total, &$byAccount) {
            foreach ($orders as $order) {
                $row = $this->profits->forOrder($order);
                $byAccount[$order->channel_account_id] ??= $this->emptyTotals() + ['name' => $order->account?->name ?? '-'];
                $this->addTo($total, $row);
                $this->addTo($byAccount[$order->channel_account_id], $row);
            }
        });

        $orders = $query()->with(['items', 'account:id,name,channel'])
            ->orderByDesc('ordered_at')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $rows = $orders->getCollection()->mapWithKeys(fn (ChannelOrder $o) => [$o->id => $this->profits->forOrder($o)]);
        $byAccount = collect($byAccount)->sortBy('name');

        if (NextFrontendResponses::wantsNext($request)) {
            // JSON memuat semua kunci; HPP/laba hanya untuk prices.view_cost,
            // sama dengan kolom yang digambar Blade. Daftar per toko dikirim
            // sebagai list agar urutan nama tetap.
            $orders->getCollection()->each->makeHidden(['buyer_name', 'finance_breakdown']);
            $rows = $rows->map(fn (array $row) => $this->visibleRow($row, $canViewCost));
            $total = $this->visibleRow($total, $canViewCost);
            $byAccount = $byAccount->map(fn (array $sum, $id) => ['id' => $id] + $this->visibleRow($sum, $canViewCost))->values();
        }

        return view('admin.channels.profit', [
            'orders' => $orders,
            'rows' => $rows,
            'total' => $total,
            'byAccount' => $byAccount,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name']),
            'from' => $from,
            'to' => $to,
            'accountId' => $filters['account'] ?? null,
            'canViewCost' => $canViewCost,
            'sourceLabels' => OrderProfitCalculator::sourceLabels(),
        ]);
    }

    public function show(Request $request, ChannelOrder $order): View
    {
        $order->load(['items.product:id,sku,name', 'account:id,name,channel']);

        $canViewCost = (bool) $request->user()?->can('prices.view_cost');
        $row = $this->profits->forOrder($order);
        $next = [];

        if (NextFrontendResponses::wantsNext($request)) {
            $order->makeHidden(['buyer_name', 'finance_breakdown']);
            $row = $this->visibleRow($row, $canViewCost);
            // Isian manual tampil di Blade untuk semua yang boleh melihat
            // halaman ini; manual_other_cost ikut terbuang penyaring laba
            // bila dikirim dengan nama kolomnya, jadi dikirim terpisah.
            $next['manual'] = [
                'fee' => $order->manual_fee_amount,
                'shipping' => $order->manual_shipping_cost,
                'other' => $order->manual_other_cost,
                'note' => $order->manual_note,
            ];
        }

        return view('admin.channels.profit-show', $next + [
            'order' => $order,
            'row' => $row,
            'canViewCost' => $canViewCost,
            'canUpdate' => (bool) $request->user()?->can('channels.update'),
            'sourceLabels' => OrderProfitCalculator::sourceLabels(),
        ]);
    }

    public function update(Request $request, ChannelOrder $order): RedirectResponse
    {
        $data = $request->validate([
            'manual_fee_amount' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT],
            'manual_shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT],
            'manual_other_cost' => ['nullable', 'numeric', 'min:-'.self::MAX_AMOUNT, 'max:'.self::MAX_AMOUNT],
            'manual_note' => ['nullable', 'string', 'max:255'],
        ]);

        $order->forceFill([
            'manual_fee_amount' => $data['manual_fee_amount'] ?? null,
            'manual_shipping_cost' => $data['manual_shipping_cost'] ?? null,
            'manual_other_cost' => $data['manual_other_cost'] ?? null,
            'manual_note' => $data['manual_note'] ?? null,
            'manual_updated_by' => $request->user()?->id,
            'manual_updated_at' => now(),
        ])->save();

        return redirect()->route('admin.channels.profit.show', $order)->with('success', 'Biaya pesanan disimpan.');
    }

    /**
     * Buang HPP, laba, dan margin bagi yang tidak berizin prices.view_cost.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function visibleRow(array $row, bool $canViewCost): array
    {
        return $canViewCost ? $row : array_diff_key($row, array_flip(['cost', 'profit', 'margin']));
    }

    /** @return array<string, float|int> */
    private function emptyTotals(): array
    {
        return ['orders' => 0, 'revenue' => 0.0, 'fee' => 0.0, 'shipping' => 0.0, 'other' => 0.0,
            'cost' => 0.0, 'profit' => 0.0, 'missing_cost' => 0, 'estimated' => 0];
    }

    private function addTo(array &$totals, array $row): void
    {
        $totals['orders']++;
        $totals['revenue'] += $row['revenue'] ?? 0;
        $totals['fee'] += $row['fee'];
        $totals['shipping'] += $row['shipping'];
        $totals['other'] += $row['other'];
        if ($row['missing_cost']) {
            $totals['missing_cost']++;
        } else {
            $totals['cost'] += $row['cost'];
            $totals['profit'] += $row['profit'] ?? 0;
        }
        if ($row['source'] === OrderProfitCalculator::SOURCE_ESTIMATE) {
            $totals['estimated']++;
        }
    }
}
