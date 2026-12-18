<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Access\FieldAccess;
use App\Channels\OrderProfitCalculator;
use App\Channels\ProfitReport;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Services\TableExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laba per pesanan marketplace dan ringkasannya per toko. HPP dan laba
 * hanya tampil untuk peran yang punya izin fields.cost + fields.profit.
 */
class ChannelProfitController extends Controller implements HasMiddleware
{
    private const MAX_AMOUNT = 1000000000000;

    /** Baris per SKU yang dikirim ke halaman; selengkapnya lewat Excel. */
    private const SKU_ROWS = 300;

    private const COST_KEYS = ['cost', 'profit', 'margin', 'loss_orders', 'profit_per_unit', 'costed_revenue'];

    public function __construct(
        private readonly OrderProfitCalculator $profits,
        private readonly ProfitReport $report,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:channels.view', only: ['index', 'show', 'export']),
            new Middleware('can:channels.update', only: ['update']),
            // Halaman ini berisi omzet per pesanan; biaya manual = data laba.
            new Middleware('can:fields.selling_price'),
            new Middleware('can:fields.profit', only: ['update']),
        ];
    }

    public function index(Request $request): View
    {
        [$from, $to, $filters] = $this->filters($request);
        $canViewCost = FieldAccess::allowsCostAndProfit($request->user());
        $report = $this->report->build($this->report->query($from, $to, $filters['account'] ?? null));

        // Saringan untung/rugi butuh hitungan laba: ambil id dari hasil hitung,
        // lalu muat halaman yang diminta saja.
        $laba = $canViewCost ? ($filters['laba'] ?? null) : null;
        $query = $this->report->query($from, $to, $filters['account'] ?? null)->with(['items', 'account:id,name,channel']);

        if ($laba !== null) {
            $ids = $report['ids'][$laba];
            $page = LengthAwarePaginator::resolveCurrentPage();
            $slice = array_slice($ids, ($page - 1) * 50, 50);
            $found = $query->whereKey($slice)->get()->keyBy('id');
            $orders = new LengthAwarePaginator(
                collect($slice)->map(fn (int $id) => $found->get($id))->filter()->values(),
                count($ids), 50, $page, ['path' => $request->url(), 'query' => $request->query()],
            );
        } else {
            $orders = $query->orderByDesc('ordered_at')->orderByDesc('id')->paginate(50)->withQueryString();
        }

        $rows = $orders->getCollection()->mapWithKeys(fn (ChannelOrder $o) => [$o->id => $this->profits->forOrder($o)]);

        // JSON memuat semua kunci; HPP/laba hanya untuk fields.cost + fields.profit.
        // Daftar per toko & per SKU dikirim sebagai list agar urutan tetap.
        $orders->getCollection()->each->makeHidden(['buyer_name', 'finance_breakdown']);
        $rows = $rows->map(fn (array $row) => $this->visibleRow($row, $canViewCost));
        $total = $this->visibleRow($report['total'], $canViewCost);
        $byAccount = collect($report['accounts'])->sortBy('name')
            ->map(fn (array $sum, $id) => ['id' => $id] + $this->visibleRow($sum, $canViewCost))->values();
        $skus = collect($report['skus']);
        $bySku = ($canViewCost ? $skus : $skus->sortByDesc('revenue'))
            ->take(self::SKU_ROWS)->map(fn (array $sum) => $this->visibleRow($sum, $canViewCost))->values();

        return view('admin.channels.profit', [
            'orders' => $orders,
            'rows' => $rows,
            'total' => $total,
            'byAccount' => $byAccount,
            'bySku' => $bySku,
            'skuCount' => $skus->count(),
            'lossSkuCount' => $canViewCost ? $skus->filter(fn ($s) => $s['profit'] < 0)->count() : null,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name']),
            'from' => $from,
            'to' => $to,
            'accountId' => $filters['account'] ?? null,
            'laba' => $laba,
            'labaFilters' => ProfitReport::FILTERS,
            'canViewCost' => $canViewCost,
            'sourceLabels' => OrderProfitCalculator::sourceLabels(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$from, $to, $filters] = $this->filters($request);
        $canViewCost = FieldAccess::allowsCostAndProfit($request->user());
        $report = $this->report->build($this->report->query($from, $to, $filters['account'] ?? null));
        $sources = OrderProfitCalculator::sourceLabels();
        $laba = $canViewCost ? ($filters['laba'] ?? null) : null;
        $only = $laba !== null ? array_flip($report['ids'][$laba]) : null;
        $money = fn ($v) => $v === null ? null : round((float) $v);

        $orders = function () use ($from, $to, $filters, $only, $sources, $money) {
            $query = $this->report->query($from, $to, $filters['account'] ?? null)
                ->with(['items', 'account:id,name'])->orderBy('ordered_at')->orderBy('id');

            foreach ($query->lazy(500) as $order) {
                if ($only !== null && ! isset($only[$order->id])) {
                    continue;
                }
                $row = $this->profits->forOrder($order);
                yield [
                    $order->external_order_id, $order->account?->name, $order->ordered_at?->format('Y-m-d H:i'),
                    $money($row['revenue']), $money($row['fee']), $money($row['shipping']), $money($row['voucher']), $money($row['other']),
                    $money($row['received']), $row['missing_cost'] ? null : $money($row['cost']), $money($row['profit']), $row['margin'],
                    $sources[$row['source']] ?? $row['source'],
                ];
            }
        };

        return TableExport::make('Laba per Pesanan Marketplace')
            ->note('Periode pesanan '.$from->format('d/m/Y').' - '.$to->format('d/m/Y').', dicetak '.now()->format('d/m/Y H:i'))
            ->note($laba ? 'Saringan laba: '.ProfitReport::FILTERS[$laba] : null)
            ->sheet('Per Pesanan', [
                ['Pesanan', 'text'], ['Toko', 'text'], ['Tanggal', 'text'], ['Penjualan (Rp)', 'sum'],
                ['Potongan (Rp)', 'sum', 'profit'], ['Ongkir Ditanggung (Rp)', 'sum', 'profit'], ['Voucher Penjual (Rp)', 'sum', 'profit'],
                ['Biaya Lain (Rp)', 'sum', 'profit'], ['Dana Diterima (Rp)', 'sum', 'profit'], ['HPP (Rp)', 'sum', 'cost'],
                ['Laba (Rp)', 'sum', 'profit'], ['Margin %', 'number', 'profit'], ['Sumber', 'text'],
            ], $orders())
            ->sheet('Per SKU', [
                ['SKU', 'text'], ['Nama Barang', 'text'], ['Pesanan', 'sum'], ['Unit', 'sum'], ['Penjualan (Rp)', 'sum'],
                ['Potongan (Rp)', 'sum', 'profit'], ['Ongkir (Rp)', 'sum', 'profit'], ['Voucher (Rp)', 'sum', 'profit'], ['Biaya Lain (Rp)', 'sum', 'profit'],
                ['HPP (Rp)', 'sum', 'cost'], ['Laba (Rp)', 'sum', 'profit'], ['Margin %', 'number', 'profit'], ['Laba per Unit (Rp)', 'number', 'profit'],
                ['Pesanan Rugi', 'sum', 'profit'], ['Unit Tanpa HPP', 'sum'],
            ], collect($report['skus'])->map(fn (array $s) => [
                $s['sku'], $s['name'], $s['orders'], $s['units'], $money($s['revenue']), $money($s['fee']), $money($s['shipping']),
                $money($s['voucher']), $money($s['other']), $money($s['cost']), $money($s['profit']), $s['margin'],
                $money($s['profit_per_unit']), $s['loss_orders'], $s['missing_cost_units'],
            ])->values())
            ->sheet('Per Toko', [
                ['Toko', 'text'], ['Pesanan', 'sum'], ['Penjualan (Rp)', 'sum'], ['Potongan (Rp)', 'sum', 'profit'],
                ['Ongkir (Rp)', 'sum', 'profit'], ['Voucher (Rp)', 'sum', 'profit'], ['Biaya Lain (Rp)', 'sum', 'profit'],
                ['HPP (Rp)', 'sum', 'cost'], ['Laba (Rp)', 'sum', 'profit'], ['Pesanan Rugi', 'sum', 'profit'], ['Pesanan Tanpa HPP', 'sum'],
            ], collect($report['accounts'])->sortBy('name')->map(fn (array $a) => [
                $a['name'], $a['orders'], $money($a['revenue']), $money($a['fee']), $money($a['shipping']), $money($a['voucher']),
                $money($a['other']), $money($a['cost']), $money($a['profit']), $a['loss_orders'], $a['missing_cost'],
            ])->values())
            ->download('laba-per-pesanan-'.$from->toDateString().'.xlsx');
    }

    public function show(Request $request, ChannelOrder $order): View
    {
        $order->load(['items.product:id,sku,name', 'account:id,name,channel']);

        $canViewCost = FieldAccess::allowsCostAndProfit($request->user());
        $row = $this->profits->forOrder($order);
        $next = [];

        $order->makeHidden(['buyer_name', 'finance_breakdown']);
        $row = $this->visibleRow($row, $canViewCost);
        // Isian manual tampil untuk semua yang boleh melihat halaman ini;
        // manual_other_cost ikut terbuang penyaring laba
        // bila dikirim dengan nama kolomnya, jadi dikirim terpisah.
        $next['manual'] = [
            'fee' => $order->manual_fee_amount,
            'shipping' => $order->manual_shipping_cost,
            'voucher' => $order->manual_voucher_amount,
            'other' => $order->manual_other_cost,
            'note' => $order->manual_note,
        ];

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
            'manual_voucher_amount' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT],
            'manual_other_cost' => ['nullable', 'numeric', 'min:-'.self::MAX_AMOUNT, 'max:'.self::MAX_AMOUNT],
            'manual_note' => ['nullable', 'string', 'max:255'],
        ]);

        $order->forceFill([
            'manual_fee_amount' => $data['manual_fee_amount'] ?? null,
            'manual_shipping_cost' => $data['manual_shipping_cost'] ?? null,
            'manual_voucher_amount' => $data['manual_voucher_amount'] ?? null,
            'manual_other_cost' => $data['manual_other_cost'] ?? null,
            'manual_note' => $data['manual_note'] ?? null,
            'manual_updated_by' => $request->user()?->id,
            'manual_updated_at' => now(),
        ])->save();

        return redirect()->route('admin.channels.profit.show', $order)->with('success', 'Biaya pesanan disimpan.');
    }

    /**
     * Buang HPP, laba, margin (dan turunannya) bagi yang tidak berizin fields.cost + fields.profit.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function visibleRow(array $row, bool $canViewCost): array
    {
        return $canViewCost ? $row : array_diff_key($row, array_flip(self::COST_KEYS));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: array<string, mixed>} */
    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'account' => ['nullable', 'integer'],
            'laba' => ['nullable', Rule::in(array_keys(ProfitReport::FILTERS))],
        ]);

        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'])->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'])->startOfDay() : $to->subDays(29)->startOfDay();
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }

        return [$from, $to, $filters];
    }
}
