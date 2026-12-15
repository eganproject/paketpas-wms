<?php

namespace App\Console\Commands;

use App\Channels\ChannelRegistry;
use App\Jobs\Channels\PullChannelListings;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PushChannelStock;
use App\Jobs\Channels\RefreshChannelCredentials;
use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Pengatur jadwal sinkron semua toko (semua tenant). Dijalankan penjadwal
 * tiap menit; ia sendiri tidak memanggil marketplace, hanya mengantrekan
 * pekerjaan untuk toko yang memang sudah waktunya:
 *
 *  - polling pesanan: tiap 10 menit, atau 30 menit bila webhook toko hidup
 *  - kirim stok yang berubah (cadangan bila notifikasi terlewat): tiap 15 menit
 *  - rekonsiliasi stok penuh: sekali per channels.stock.full_push_hours
 *  - perbarui token toko yang hampir kedaluwarsa
 *  - tarik ulang katalog: sekali per channels.listings.pull_hours, atau
 *    lanjutan tarikan yang terhenti batas laju
 *
 * Setiap pekerjaan membawa tenant_id tokonya.
 */
class DispatchChannelSync extends Command
{
    protected $signature = 'channels:dispatch {--dry-run : Tampilkan saja, jangan antrekan}';

    protected $description = 'Antrekan sinkron marketplace untuk toko yang sudah waktunya';

    public function handle(ChannelRegistry $registry, TenantContext $context): int
    {
        if ($registry->channels() === []) {
            $this->line('Belum ada driver marketplace yang aktif.');

            return self::SUCCESS;
        }

        $accounts = $context->withoutTenancy(fn () => ChannelAccount::query()
            ->usable()
            ->whereIn('channel', $registry->channels())
            ->whereHas('tenant', fn ($q) => $q->where('is_active', true))
            ->where(fn ($q) => $q->whereNull('throttled_until')->orWhere('throttled_until', '<=', now()))
            ->orderBy('id')
            ->get());

        $queued = 0;

        foreach ($accounts as $account) {
            $tenantId = (int) $account->tenant_id;

            $queued += $context->run($tenantId, function () use ($account, $tenantId) {
                $jobs = [];

                $expiresAt = $account->access_token_expires_at;
                if ($expiresAt === null || $expiresAt->lte(now()->addMinutes((int) config('channels.credentials.refresh_before_minutes', 60)))) {
                    $jobs[] = new RefreshChannelCredentials($tenantId, $account->id);
                }

                if ($this->listingsDue($account)) {
                    $jobs[] = new PullChannelListings($tenantId, $account->id);
                }

                if ($account->order_sync_enabled && $account->orderPollDue()) {
                    $jobs[] = new PullChannelOrders($tenantId, $account->id);
                }

                if ($account->stock_push_enabled) {
                    if ($account->fullStockPushDue()) {
                        $jobs[] = new PushChannelStock($tenantId, $account->id, 'schedule', null, true);
                    } elseif ($account->last_stock_push_at === null || $account->last_stock_push_at->lte(now()->subMinutes(15))) {
                        $jobs[] = new PushChannelStock($tenantId, $account->id);
                    }
                }

                foreach ($jobs as $job) {
                    $this->line(sprintf('tenant %d, toko %d (%s): %s', $tenantId, $account->id, $account->channel, class_basename($job)));

                    if (! $this->option('dry-run')) {
                        dispatch($job);
                    }
                }

                return count($jobs);
            });
        }

        $this->info("{$queued} pekerjaan.");

        return self::SUCCESS;
    }

    private function listingsDue(ChannelAccount $account): bool
    {
        if (is_array($account->setting(PullChannelListings::RESUME_KEY))) {
            return true;
        }

        $last = ChannelSyncRun::query()
            ->where('channel_account_id', $account->id)
            ->where('operation', 'listings_pull')
            ->whereIn('status', ['success', 'partial', 'running'])
            ->max('started_at');

        return $last === null || now()->subHours((int) config('channels.listings.pull_hours', 24))->gte($last);
    }
}
