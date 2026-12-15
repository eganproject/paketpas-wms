<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelOrderFulfillment;
use App\Channels\ChannelOrderIngestor;
use App\Channels\ChannelRegistry;
use App\Channels\ChannelStockNotifier;
use App\Models\ChannelAccount;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Jaring pengaman polling pesanan: menarik pesanan yang berubah sejak
 * tarikan terakhir (tumpang tindih beberapa menit). Webhook tetap jalur
 * utama; jadwal polling dibuat jarang bila webhook toko hidup.
 */
class PullChannelOrders extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 600;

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
        return 'orders_pull';
    }

    public function process(
        ChannelRegistry $registry,
        ChannelOrderIngestor $ingestor,
        ChannelOrderFulfillment $fulfillment,
        ChannelStockNotifier $notifier,
    ): void {
        try {
            $this->pull($registry, $ingestor, $fulfillment);
        } finally {
            // Pesanan baru/batal mengubah stok tersedia di toko lain yang
            // menjual barang yang sama: kirim sekali untuk seluruh tarikan.
            $notifier->productsChanged($ingestor->takeTouchedProducts());
        }
    }

    private function pull(ChannelRegistry $registry, ChannelOrderIngestor $ingestor, ChannelOrderFulfillment $fulfillment): void
    {
        $this->runForAccount(function (ChannelAccount $account) use ($registry, $ingestor, $fulfillment) {
            if (! $account->order_sync_enabled) {
                return ['skipped', 0, 'Sinkron pesanan dimatikan.'];
            }

            $driver = $registry->for($account->channel);
            $since = $account->orders_synced_until
                ? $account->orders_synced_until->copy()->subMinutes((int) config('channels.polling.overlap_minutes', 5))
                : now()->subDays((int) config('channels.polling.initial_days', 3));

            $cursor = null;
            $count = 0;
            $syncedUntil = null;
            $maxPages = max(1, (int) config('channels.polling.max_pages', 20));

            for ($page = 1; $page <= $maxPages; $page++) {
                $result = $driver->fetchOrders($account, $since, $cursor);

                foreach ($result->orders as $order) {
                    $ingestor->ingest($account, $order);
                    $count++;
                }

                $cursor = $result->nextCursor;
                $syncedUntil = $result->syncedUntil;

                // Jendela waktu yang sudah pasti lengkap disimpan segera,
                // supaya tarikan besar yang terhenti (batas laju) dilanjutkan
                // dari sini, bukan diulang dari awal.
                if ($cursor !== null && $syncedUntil !== null
                    && ($account->orders_synced_until === null || $syncedUntil->gt($account->orders_synced_until))) {
                    $account->forceFill(['orders_synced_until' => $syncedUntil])->save();
                }

                if ($cursor === null) {
                    break;
                }
            }

            // Pesanan yang tadinya menunggu resi/pemetaan SKU dicoba lagi
            // tanpa memanggil marketplace.
            $fulfillment->retryWaiting($account->id);

            $account->forceFill([
                'last_order_poll_at' => now(),
                // Hanya maju bila semua halaman sudah terbaca.
                'orders_synced_until' => $cursor === null ? ($syncedUntil ?? now()) : $account->orders_synced_until,
            ])->save();

            return [$cursor === null ? 'success' : 'partial', $count, "{$count} pesanan"];
        });
    }
}
