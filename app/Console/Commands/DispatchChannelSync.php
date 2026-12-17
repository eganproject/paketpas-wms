<?php

namespace App\Console\Commands;

use App\Billing\BillingState;
use App\Billing\ModuleAccess;
use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsOrderFinance;
use App\Channels\Contracts\SupportsPayouts;
use App\Channels\Contracts\SupportsPricePush;
use App\Channels\Contracts\SupportsReturns;
use App\Jobs\Channels\PullChannelListings;
use App\Jobs\Channels\PullChannelOrderFinance;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PullChannelPayouts;
use App\Jobs\Channels\PullChannelReturns;
use App\Jobs\Channels\PushChannelPrices;
use App\Jobs\Channels\PushChannelStock;
use App\Jobs\Channels\RefreshChannelCredentials;
use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use App\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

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
 *  - tarik retur (bila sinkron pesanan aktif): sekali per channels.returns.pull_minutes
 *  - rincian dana pesanan selesai (laba per pesanan): sekali per
 *    channels.finance.pull_minutes, paling banyak channels.finance.per_run pesanan
 *  - kirim harga yang berubah (bila saklar harga toko menyala): tiap
 *    channels.pricing.push_minutes, cadangan untuk perubahan dari halaman Harga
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

            // Langganan ditangguhkan/berhenti: tidak ada sinkron. Toko
            // mengejar lagi dari kursor terakhir begitu aktif kembali.
            if (app(BillingState::class)->isReadOnly($tenantId)) {
                continue;
            }

            $queued += $context->run($tenantId, function () use ($account, $tenantId, $registry) {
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

                if ($account->order_sync_enabled && $registry->for($account->channel) instanceof SupportsReturns
                    && $this->due($account, 'returns_pull', now()->subMinutes((int) config('channels.returns.pull_minutes', 60)))) {
                    $jobs[] = new PullChannelReturns($tenantId, $account->id);
                }

                if ($account->order_sync_enabled && $registry->for($account->channel) instanceof SupportsOrderFinance
                    && $this->due($account, 'finance_pull', now()->subMinutes((int) config('channels.finance.pull_minutes', 60)))) {
                    $jobs[] = new PullChannelOrderFinance($tenantId, $account->id);
                }

                if ($account->order_sync_enabled && $registry->for($account->channel) instanceof SupportsPayouts
                    && ModuleAccess::active(ModuleAccess::SETTLEMENTS)
                    && $this->due($account, 'payouts_pull', now()->subHours((int) config('channels.payouts.pull_hours', 6)))) {
                    $jobs[] = new PullChannelPayouts($tenantId, $account->id);
                }

                if ($account->stock_push_enabled) {
                    if ($account->fullStockPushDue()) {
                        $jobs[] = new PushChannelStock($tenantId, $account->id, 'schedule', null, true);
                    } elseif ($account->last_stock_push_at === null || $account->last_stock_push_at->lte(now()->subMinutes(15))) {
                        $jobs[] = new PushChannelStock($tenantId, $account->id);
                    }
                }

                if ($account->price_push_enabled && $registry->for($account->channel) instanceof SupportsPricePush
                    && ($account->last_price_push_at === null
                        || $account->last_price_push_at->lte(now()->subMinutes((int) config('channels.pricing.push_minutes', 15))))) {
                    $jobs[] = new PushChannelPrices($tenantId, $account->id);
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

        return $this->due($account, 'listings_pull', now()->subHours((int) config('channels.listings.pull_hours', 24)));
    }

    /** Belum ada jalan (berhasil/sebagian/sedang jalan) sejak $since. */
    private function due(ChannelAccount $account, string $operation, DateTimeInterface $since): bool
    {
        $last = ChannelSyncRun::query()
            ->where('channel_account_id', $account->id)
            ->where('operation', $operation)
            ->whereIn('status', ['success', 'partial', 'running'])
            ->max('started_at');

        return $last === null || $since >= Carbon::parse($last);
    }
}
