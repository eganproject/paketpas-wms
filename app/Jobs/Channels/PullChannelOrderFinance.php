<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsOrderFinance;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\SecretRedactor;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Baca rincian potongan dan dana diterima untuk pesanan yang sudah selesai,
 * sekali per pesanan, paling banyak channels.finance.per_run per jalan.
 * Pesanan yang gagal dibaca dicatat (finance_error) dan tidak diulang di
 * jalan yang sama; isian manual tidak pernah ditimpa.
 */
class PullChannelOrderFinance extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 900;

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId;
    }

    protected function budget(): string
    {
        return 'orders';
    }

    protected function operation(): string
    {
        return 'finance_pull';
    }

    public function process(ChannelRegistry $registry): void
    {
        // Saklar utama mati: tidak ada panggilan ke marketplace.
        if (! config('channels.sync_enabled')) {
            return;
        }

        $this->runForAccount(function (ChannelAccount $account) use ($registry) {
            $driver = $registry->for($account->channel);

            if (! $driver instanceof SupportsOrderFinance) {
                return ['skipped', 0, 'Marketplace ini belum mendukung rincian dana pesanan.'];
            }

            $orders = ChannelOrder::query()
                ->where('channel_account_id', $account->id)
                ->where('status', ChannelOrder::STATUS_COMPLETED)
                ->whereNull('finance_synced_at')
                ->where(fn ($q) => $q->whereNull('ordered_at')
                    ->orWhere('ordered_at', '>=', now()->subDays((int) config('channels.finance.max_age_days', 60))))
                // Yang pernah ditolak dibaca paling akhir, supaya tidak menyumbat.
                ->orderByRaw('CASE WHEN finance_error IS NULL THEN 0 ELSE 1 END')
                ->orderBy('id')
                ->limit(max(1, (int) config('channels.finance.per_run', 30)))
                ->get();

            $done = 0;
            $failed = 0;

            foreach ($orders as $order) {
                try {
                    $finance = $driver->fetchOrderFinance($account, $order->external_order_id);
                } catch (ChannelPermanentError $e) {
                    // Pesanan ini ditolak marketplace; yang lain tetap dibaca.
                    // Galat lain (batas laju, token, jaringan) menghentikan
                    // jalan ini dan sisanya diambil jalan berikutnya.
                    $order->forceFill(['finance_error' => SecretRedactor::message(class_basename($e).': '.$e->getMessage(), $account, 255)])->save();
                    $failed++;

                    continue;
                }

                if ($finance === null) {
                    continue; // belum ada rincian; dicoba lagi nanti
                }

                $order->forceFill([
                    'fee_amount' => $finance->feeAmount,
                    'shipping_cost_amount' => $finance->shippingCost,
                    'settlement_amount' => $finance->settlementAmount,
                    'finance_breakdown' => $finance->breakdown,
                    'finance_synced_at' => now(),
                    'finance_error' => null,
                ])->save();
                $done++;
            }

            if ($orders->isEmpty()) {
                return ['skipped', 0, 'Tidak ada pesanan selesai yang menunggu rincian dana.'];
            }

            return [$failed === 0 ? 'success' : ($done > 0 ? 'partial' : 'failed'), $done, "{$done} pesanan, {$failed} gagal"];
        });
    }
}
