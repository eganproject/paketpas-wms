<?php

namespace App\Channels;

use App\Models\ChannelOrder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi dana marketplace per pesanan (docs/REKONSILIASI-DANA.md).
 *
 *   dana seharusnya = settlement_amount dari rincian dana pesanan
 *   dana cair       = payout_amount, jumlah channel_payouts pesanan itu
 *
 * Keadaan tiap pesanan (kolom hitung recon_state):
 *   resolved    sudah ditandai diperiksa
 *   unexpected  dana cair untuk pesanan batal/retur
 *   difference  dana cair berbeda dari dana seharusnya (> toleransi)
 *   matched     dana cair cocok (atau dana seharusnya belum diketahui)
 *   late        pesanan selesai/terkirim, belum cair setelah late_days hari
 *   waiting     dikirim/selesai, belum cair, masih wajar
 *   none        belum dibayar/belum dikirim/batal tanpa dana: tidak dihitung
 */
class SettlementReconciler
{
    public const STATES = [
        'late' => 'Terlambat cair',
        'difference' => 'Ada selisih',
        'unexpected' => 'Cair di pesanan batal/retur',
        'waiting' => 'Menunggu cair',
        'matched' => 'Cocok',
        'resolved' => 'Sudah diperiksa',
    ];

    /** Keadaan yang perlu ditindaklanjuti. */
    public const PROBLEMS = ['late', 'difference', 'unexpected'];

    /** SQL keadaan rekonsiliasi + nilai ikatannya. */
    public function stateSql(): array
    {
        // Angka ditulis langsung (bukan ikatan): SQLite membandingkan angka
        // dengan ikatan teks sebagai teks.
        $tolerance = number_format(max(0, (float) config('channels.payouts.tolerance', 1)), 2, '.', '');
        $lateCutoff = now()->subDays((int) config('channels.payouts.late_days', 14))->format('Y-m-d H:i:s');

        $sql = "CASE
            WHEN recon_resolved_at IS NOT NULL THEN 'resolved'
            WHEN payout_amount IS NOT NULL AND status IN ('cancelled', 'returned') AND payout_amount > 0 THEN 'unexpected'
            WHEN payout_amount IS NOT NULL AND settlement_amount IS NOT NULL AND ABS(payout_amount - settlement_amount) > {$tolerance} THEN 'difference'
            WHEN payout_amount IS NOT NULL THEN 'matched'
            WHEN status IN ('completed', 'delivered') AND COALESCE(external_updated_at, ordered_at) < ? THEN 'late'
            WHEN status IN ('shipped', 'delivered', 'completed') THEN 'waiting'
            ELSE 'none'
        END";

        return [$sql, [$lateCutoff]];
    }

    /**
     * Pesanan pada periode (tanggal pesanan) dengan kolom recon_state.
     */
    public function query(CarbonInterface $from, CarbonInterface $to, ?int $accountId = null): Builder
    {
        [$sql, $bindings] = $this->stateSql();

        return ChannelOrder::query()
            ->where('ordered_at', '>=', $from)
            ->where('ordered_at', '<', $to)
            ->when($accountId, fn (Builder $q, $id) => $q->where('channel_account_id', $id))
            ->select('channel_orders.*')
            ->selectRaw("({$sql}) as recon_state", $bindings);
    }

    /** Saring keadaan (state = salah satu STATES, "problems", atau null = semua kecuali none). */
    public function whereState(Builder $query, ?string $state): Builder
    {
        [$sql, $bindings] = $this->stateSql();

        return match (true) {
            $state === 'problems' => $query->whereRaw("({$sql}) IN ('late', 'difference', 'unexpected')", $bindings),
            $state !== null && isset(self::STATES[$state]) => $query->whereRaw("({$sql}) = ?", [...$bindings, $state]),
            default => $query->whereRaw("({$sql}) <> 'none'", $bindings),
        };
    }

    /**
     * Ringkasan per keadaan dan per toko.
     *
     * @return array{states: array<string, array{count: int, expected: float, paid: float}>, accounts: list<array<string, mixed>>, totals: array<string, float|int>}
     */
    public function summary(CarbonInterface $from, CarbonInterface $to, ?int $accountId = null): array
    {
        [$sql, $bindings] = $this->stateSql();

        $rows = ChannelOrder::query()
            ->where('ordered_at', '>=', $from)
            ->where('ordered_at', '<', $to)
            ->when($accountId, fn (Builder $q, $id) => $q->where('channel_account_id', $id))
            ->toBase()
            ->selectRaw("channel_account_id, ({$sql}) as state, COUNT(*) as n,
                SUM(COALESCE(settlement_amount, 0)) as expected,
                SUM(CASE WHEN settlement_amount IS NULL THEN COALESCE(total_amount, 0) ELSE 0 END) as estimated,
                SUM(COALESCE(payout_amount, 0)) as paid,
                SUM(COALESCE(total_amount, 0)) as sales", $bindings)
            ->groupBy('channel_account_id', 'state')
            ->get();

        $states = [];
        $accounts = [];

        foreach (array_keys(self::STATES) as $state) {
            $states[$state] = ['count' => 0, 'expected' => 0.0, 'paid' => 0.0];
        }

        foreach ($rows as $row) {
            if ($row->state === 'none') {
                continue;
            }

            $states[$row->state]['count'] += (int) $row->n;
            $states[$row->state]['expected'] += (float) $row->expected + (in_array($row->state, ['waiting', 'late'], true) ? (float) $row->estimated : 0);
            $states[$row->state]['paid'] += (float) $row->paid;

            $accounts[$row->channel_account_id] ??= ['account_id' => (int) $row->channel_account_id, 'orders' => 0, 'sales' => 0.0,
                'expected' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'problems' => 0];
            $a = &$accounts[$row->channel_account_id];
            $a['orders'] += (int) $row->n;
            $a['sales'] += (float) $row->sales;
            $a['expected'] += (float) $row->expected;
            $a['paid'] += (float) $row->paid;

            if (in_array($row->state, ['waiting', 'late'], true)) {
                $a['unpaid'] += (float) $row->expected + (float) $row->estimated;
            }

            if (in_array($row->state, self::PROBLEMS, true)) {
                $a['problems'] += (int) $row->n;
            }

            unset($a);
        }

        return [
            'states' => $states,
            'accounts' => array_values($accounts),
            'totals' => [
                'orders' => array_sum(array_column($states, 'count')),
                'paid' => array_sum(array_column($states, 'paid')),
                'unpaid' => $states['waiting']['expected'] + $states['late']['expected'],
                'late' => $states['late']['expected'],
                'difference' => $this->differenceTotal($from, $to, $accountId),
                'problems' => $states['late']['count'] + $states['difference']['count'] + $states['unexpected']['count'],
            ],
        ];
    }

    /** Σ (dana cair − dana seharusnya) untuk pesanan berselisih yang belum diperiksa. */
    private function differenceTotal(CarbonInterface $from, CarbonInterface $to, ?int $accountId): float
    {
        return (float) $this->whereState($this->query($from, $to, $accountId), 'difference')
            ->toBase()
            ->sum(DB::raw('payout_amount - settlement_amount'));
    }
}
