<?php

namespace App\Jobs\Channels;

use App\Billing\ModuleAccess;
use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsPayouts;
use App\Channels\Data\PayoutLine;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ChannelPayout;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;

/**
 * Tarik dana yang sudah dicairkan marketplace per pesanan untuk
 * Rekonsiliasi Dana. Maju per jendela waktu dari titik terakhir
 * (settings.payouts_synced_until), mundur channels.payouts.lookback_days
 * pada tarikan pertama. Hanya bila modul settlement_recon terbuka.
 */
class PullChannelPayouts extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 1800;

    public const CURSOR_KEY = 'payouts_synced_until';

    /** Jendela waktu paling banyak per jalan. */
    public const MAX_WINDOWS = 6;

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId;
    }

    protected function budget(): string
    {
        return 'payouts';
    }

    protected function operation(): string
    {
        return 'payouts_pull';
    }

    public function process(ChannelRegistry $registry): void
    {
        if (! ModuleAccess::active(ModuleAccess::SETTLEMENTS)) {
            return;
        }

        $this->runForAccount(function (ChannelAccount $account) use ($registry) {
            $driver = $registry->for($account->channel);

            if (! $driver instanceof SupportsPayouts) {
                return ['skipped', 0, 'Marketplace ini belum mendukung data pencairan dana.'];
            }

            $now = CarbonImmutable::now();
            $stored = $account->setting(self::CURSOR_KEY);
            $from = is_numeric($stored)
                ? CarbonImmutable::createFromTimestamp((int) $stored)->subHours(6) // tumpang tindih kecil: data marketplace telat masuk
                : $now->subDays((int) config('channels.payouts.lookback_days', 60));
            $count = 0;

            for ($i = 0; $i < self::MAX_WINDOWS && $from->lt($now); $i++) {
                $to = $from->addDays(max(1, $driver->payoutWindowDays()));
                $to = $to->gt($now) ? $now : $to;
                $cursor = null;
                $pages = 0;

                do {
                    $page = $driver->fetchPayouts($account, $from, $to, $cursor);
                    $count += $this->store($account, $page->lines);
                    $cursor = $page->nextCursor;
                } while ($cursor !== null && ++$pages < 50);

                $account->forceFill(['settings' => array_merge($account->settings ?? [], [self::CURSOR_KEY => $to->getTimestamp()])])->save();
                $from = $to;
            }

            $this->linkOrphans($account);

            return ['success', $count, "{$count} baris dana cair"];
        });
    }

    /** @param  list<PayoutLine>  $lines */
    private function store(ChannelAccount $account, array $lines): int
    {
        if ($lines === []) {
            return 0;
        }

        // Satu pesanan bisa muncul beberapa kali dalam satu statement (penyesuaian): dijumlah.
        $grouped = [];

        foreach ($lines as $line) {
            $key = $line->externalOrderId.'|'.$line->reference;
            $grouped[$key] ??= ['order' => $line->externalOrderId, 'reference' => $line->reference, 'amount' => 0.0, 'at' => $line->releasedAt];
            $grouped[$key]['amount'] += (float) $line->amount;

            if ($line->releasedAt !== null && ($grouped[$key]['at'] === null || $line->releasedAt->gt($grouped[$key]['at']))) {
                $grouped[$key]['at'] = $line->releasedAt;
            }
        }

        $orderIds = ChannelOrder::query()
            ->where('channel_account_id', $account->id)
            ->whereIn('external_order_id', array_unique(array_column($grouped, 'order')))
            ->pluck('id', 'external_order_id');

        DB::transaction(function () use ($account, $grouped, $orderIds) {
            foreach ($grouped as $row) {
                ChannelPayout::query()->updateOrCreate(
                    ['channel_account_id' => $account->id, 'external_order_id' => $row['order'], 'reference' => $row['reference']],
                    ['channel_order_id' => $orderIds[$row['order']] ?? null, 'amount' => round($row['amount'], 2), 'released_at' => $row['at']],
                );
            }

            self::rollUp($orderIds->values()->all());
        });

        return count($grouped);
    }

    /** Dana yang tercatat sebelum pesanannya masuk Paketpas dipasangkan belakangan. */
    private function linkOrphans(ChannelAccount $account): void
    {
        ChannelPayout::query()
            ->where('channel_account_id', $account->id)
            ->whereNull('channel_order_id')
            ->chunkById(200, function ($payouts) use ($account) {
                $orders = ChannelOrder::query()
                    ->where('channel_account_id', $account->id)
                    ->whereIn('external_order_id', $payouts->pluck('external_order_id')->unique())
                    ->pluck('id', 'external_order_id');

                foreach ($payouts as $payout) {
                    if ($id = $orders[$payout->external_order_id] ?? null) {
                        $payout->forceFill(['channel_order_id' => $id])->save();
                    }
                }

                self::rollUp($orders->values()->all());
            });
    }

    /**
     * Total dana cair & waktu cair terakhir per pesanan, disalin ke
     * channel_orders supaya laporan cukup membaca satu tabel.
     *
     * @param  list<int>  $orderIds
     */
    public static function rollUp(array $orderIds): void
    {
        if ($orderIds === []) {
            return;
        }

        $sums = ChannelPayout::query()
            ->whereIn('channel_order_id', $orderIds)
            ->groupBy('channel_order_id')
            ->selectRaw('channel_order_id, SUM(amount) as total, MAX(released_at) as last_at')
            ->get()
            ->keyBy('channel_order_id');

        foreach (ChannelOrder::query()->whereKey($orderIds)->get() as $order) {
            $sum = $sums->get($order->id);
            $order->forceFill([
                'payout_amount' => $sum ? round((float) $sum->total, 2) : null,
                'payout_released_at' => $sum?->last_at,
            ])->save();
        }
    }
}
