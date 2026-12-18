<?php

namespace App\Channels;

use App\Models\ChannelOrder;
use App\Models\ChannelOrderItem;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu kali baca semua pesanan pada periode untuk Laba per Pesanan:
 * jumlah total, ringkasan per toko, ringkasan per SKU, dan daftar id pesanan
 * rugi / tanpa HPP (untuk saringan).
 *
 * Laba per SKU: potongan, ongkir, voucher, dan biaya lain sebuah pesanan
 * dibagi ke barisnya menurut porsi penjualan baris (atau jumlah unit bila
 * harga baris kosong), lalu dikurangi HPP baris. Baris tanpa HPP tidak punya
 * laba dan dihitung terpisah.
 */
class ProfitReport
{
    public const FILTER_LOSS = 'rugi';

    public const FILTER_MISSING_COST = 'tanpa_hpp';

    public const FILTER_PROFIT = 'untung';

    public const FILTERS = [
        self::FILTER_LOSS => 'Rugi',
        self::FILTER_PROFIT => 'Untung',
        self::FILTER_MISSING_COST => 'HPP kosong',
    ];

    public function __construct(private readonly OrderProfitCalculator $profits) {}

    public function query(CarbonInterface $from, CarbonInterface $to, ?int $accountId): Builder
    {
        return ChannelOrder::query()
            ->whereIn('status', OrderProfitCalculator::COUNTED_STATUSES)
            ->whereBetween('ordered_at', [$from, $to])
            ->when($accountId, fn (Builder $q, $id) => $q->where('channel_account_id', $id));
    }

    /**
     * @return array{total: array<string, mixed>, accounts: array<int, array<string, mixed>>,
     *               skus: array<string, array<string, mixed>>, ids: array<string, array<int, int>>}
     */
    public function build(Builder $query): array
    {
        $total = self::emptyTotals();
        $accounts = [];
        $skus = [];
        $ids = [self::FILTER_LOSS => [], self::FILTER_PROFIT => [], self::FILTER_MISSING_COST => []];

        $query->with(['items.product:id,sku,name', 'account:id,name,channel'])
            ->orderByDesc('ordered_at')->orderByDesc('id')
            ->chunk(500, function ($orders) use (&$total, &$accounts, &$skus, &$ids) {
                foreach ($orders as $order) {
                    $row = $this->profits->forOrder($order);
                    $accounts[$order->channel_account_id] ??= self::emptyTotals() + ['name' => $order->account?->name ?? '-'];
                    self::addTo($total, $row);
                    self::addTo($accounts[$order->channel_account_id], $row);
                    $this->addSkus($skus, $order, $row);

                    $ids[match (true) {
                        $row['profit'] === null => self::FILTER_MISSING_COST,
                        $row['profit'] < 0 => self::FILTER_LOSS,
                        default => self::FILTER_PROFIT,
                    }][] = $order->id;
                }
            });

        foreach ($skus as &$sku) {
            $sku['margin'] = $sku['costed_revenue'] > 0 ? round($sku['profit'] / $sku['costed_revenue'] * 100, 1) : null;
            if ($sku['units'] > 0 && $sku['missing_cost_units'] === 0) {
                $sku['profit_per_unit'] = round($sku['profit'] / $sku['units'], 2);
            }
        }
        unset($sku);

        // Paling rugi di atas: yang dicari pemilik toko adalah SKU yang bocor.
        uasort($skus, fn (array $a, array $b) => [$a['missing_cost_units'] === $a['units'] ? 1 : 0, $a['profit'], $a['sku']]
            <=> [$b['missing_cost_units'] === $b['units'] ? 1 : 0, $b['profit'], $b['sku']]);

        return ['total' => $total, 'accounts' => $accounts, 'skus' => $skus, 'ids' => $ids];
    }

    /** @param  array<string, mixed>  $row */
    private function addSkus(array &$skus, ChannelOrder $order, array $row): void
    {
        $items = $order->items->filter(fn (ChannelOrderItem $i) => $i->quantity > 0)->values();
        if ($items->isEmpty()) {
            return;
        }

        $lines = $items->map(fn (ChannelOrderItem $i) => OrderProfitCalculator::lineRevenue($i));
        $byRevenue = $lines->every(fn ($v) => $v !== null) && $lines->sum() > 0;
        $weights = $byRevenue ? $lines : $items->map(fn (ChannelOrderItem $i) => (float) $i->quantity);
        $weightSum = (float) $weights->sum();
        $deductions = ['fee' => $row['fee'], 'shipping' => $row['shipping'], 'voucher' => $row['voucher'], 'other' => $row['other']];

        foreach ($items as $index => $item) {
            $share = $weightSum > 0 ? $weights[$index] / $weightSum : 0;
            $key = $item->product_id ? 'p'.$item->product_id : 'x'.mb_strtolower((string) ($item->external_sku ?: $item->name ?: '-'));

            $skus[$key] ??= [
                'key' => $key,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? ($item->external_sku ?: '-'),
                'name' => $item->product?->name ?? $item->name,
                'mapped' => $item->product_id !== null,
                'orders' => 0, 'units' => 0, 'revenue' => 0.0, 'fee' => 0.0, 'shipping' => 0.0, 'voucher' => 0.0,
                'other' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'costed_revenue' => 0.0, 'loss_orders' => 0,
                'missing_cost_units' => 0, 'margin' => null, 'profit_per_unit' => null,
            ];

            $sku = &$skus[$key];
            $lineRevenue = $byRevenue ? (float) $lines[$index] : round((float) ($row['revenue'] ?? 0) * $share, 2);
            $lineDeduction = 0.0;
            foreach ($deductions as $field => $amount) {
                $part = round((float) $amount * $share, 2);
                $sku[$field] += $part;
                $lineDeduction += $part;
            }

            $sku['orders']++;
            $sku['units'] += $item->quantity;
            $sku['revenue'] += $lineRevenue;

            if ($item->unit_cost === null) {
                $sku['missing_cost_units'] += $item->quantity;
            } else {
                $lineCost = round((float) $item->unit_cost * $item->quantity, 2);
                $lineProfit = round($lineRevenue - $lineDeduction - $lineCost, 2);
                $sku['cost'] += $lineCost;
                $sku['profit'] += $lineProfit;
                $sku['costed_revenue'] += $lineRevenue;
                if ($lineProfit < 0) {
                    $sku['loss_orders']++;
                }
            }
            unset($sku);
        }
    }

    /** @return array<string, float|int> */
    public static function emptyTotals(): array
    {
        return ['orders' => 0, 'revenue' => 0.0, 'fee' => 0.0, 'shipping' => 0.0, 'voucher' => 0.0, 'other' => 0.0,
            'cost' => 0.0, 'profit' => 0.0, 'loss_orders' => 0, 'missing_cost' => 0, 'estimated' => 0, 'paid_out' => 0];
    }

    /** @param  array<string, mixed>  $row */
    public static function addTo(array &$totals, array $row): void
    {
        $totals['orders']++;
        $totals['revenue'] += $row['revenue'] ?? 0;
        $totals['fee'] += $row['fee'];
        $totals['shipping'] += $row['shipping'];
        $totals['voucher'] += $row['voucher'];
        $totals['other'] += $row['other'];
        if ($row['missing_cost']) {
            $totals['missing_cost']++;
        } else {
            $totals['cost'] += $row['cost'];
            $totals['profit'] += $row['profit'] ?? 0;
            if (($row['profit'] ?? 0) < 0) {
                $totals['loss_orders']++;
            }
        }
        if ($row['source'] === OrderProfitCalculator::SOURCE_ESTIMATE) {
            $totals['estimated']++;
        }
        if ($row['payout'] !== null) {
            $totals['paid_out']++;
        }
    }
}
