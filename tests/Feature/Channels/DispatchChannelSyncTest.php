<?php

namespace Tests\Feature\Channels;

use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PushChannelStock;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DispatchChannelSyncTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    public function test_without_drivers_nothing_is_queued(): void
    {
        Queue::fake();

        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_due_work_is_queued_per_shop_with_its_own_tenant(): void
    {
        $this->setUpFakeChannel();
        Queue::fake();

        $a = $this->account('SHOP-A', ['stock_push_enabled' => true]);
        $b = $this->makeTenant('klien-b');
        $accountB = $this->as($b, fn () => $this->account('SHOP-B'));
        $this->as($b, fn () => $this->account('SHOP-C', ['is_active' => false]));

        app(TenantContext::class)->setFallback(null);
        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertPushed(PullChannelOrders::class, 2);
        Queue::assertPushed(PullChannelOrders::class, fn ($job) => $job->accountId === $a->id && $job->tenantId === 1);
        Queue::assertPushed(PullChannelOrders::class, fn ($job) => $job->accountId === $accountB->id && $job->tenantId === $b->id);
        // Toko B belum menyalakan kirim stok.
        Queue::assertPushed(PushChannelStock::class, 1);
        Queue::assertPushed(PushChannelStock::class, fn ($job) => $job->accountId === $a->id && $job->full);
    }

    public function test_polling_is_sparse_when_webhooks_are_alive_and_throttled_shops_are_skipped(): void
    {
        $this->setUpFakeChannel();
        Queue::fake();

        $live = $this->account('SHOP-LIVE');
        $live->forceFill(['last_webhook_at' => now()->subMinutes(5), 'last_order_poll_at' => now()->subMinutes(15)])->save();
        $quiet = $this->account('SHOP-QUIET');
        $quiet->forceFill(['last_order_poll_at' => now()->subMinutes(15)])->save();
        $paused = $this->account('SHOP-PAUSED');
        $paused->forceFill(['throttled_until' => now()->addMinutes(10)])->save();

        app(TenantContext::class)->setFallback(null);
        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertPushed(PullChannelOrders::class, 1);
        Queue::assertPushed(PullChannelOrders::class, fn ($job) => $job->accountId === $quiet->id);
    }
}
