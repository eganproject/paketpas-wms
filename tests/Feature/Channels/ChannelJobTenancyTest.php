<?php

namespace Tests\Feature\Channels;

use App\Jobs\Channels\ProcessChannelWebhook;
use App\Jobs\Channels\PullChannelListings;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PushChannelStock;
use App\Jobs\Concerns\TenantAwareJob;
use App\Models\ChannelOrder;
use App\Tenancy\MissingTenantException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Pekerjaan antrean wajib membawa tenant_id dan menolak berjalan tanpanya. */
class ChannelJobTenancyTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
    }

    public function test_every_queued_job_in_the_app_carries_a_tenant(): void
    {
        $found = 0;

        foreach (Finder::create()->files()->in(app_path('Jobs'))->name('*.php') as $file) {
            $class = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || $reflection->isTrait() || ! $reflection->implementsInterface(ShouldQueue::class)) {
                continue;
            }

            $found++;
            $this->assertContains(TenantAwareJob::class, class_uses_recursive($class), "{$class} tidak memakai TenantAwareJob.");
        }

        $this->assertGreaterThanOrEqual(4, $found);
    }

    public function test_jobs_without_tenant_id_refuse_to_run_even_inside_a_tenant_context(): void
    {
        $account = $this->account('SHOP-1');
        $this->fake->addOrder('SHOP-1', $this->orderData('O-1'));

        foreach ([
            new PullChannelOrders(1, $account->id),
            new PushChannelStock(1, $account->id),
            new PullChannelListings(1, $account->id),
            new ProcessChannelWebhook(1, 1),
        ] as $job) {
            // Isi antrean yang rusak/dipalsukan: tenant_id hilang.
            $job->tenantId = null;

            try {
                $job->handle();
                $this->fail(get_class($job).' berjalan tanpa tenant_id.');
            } catch (MissingTenantException) {
                // sesuai harapan
            }
        }

        $this->assertSame([], $this->fake->calls);
        $this->assertSame(0, ChannelOrder::count());
    }

    public function test_a_job_for_another_tenant_cannot_be_created_from_inside_a_tenant(): void
    {
        $b = $this->makeTenant('klien-b');

        $this->expectException(LogicException::class);

        new PullChannelOrders($b->id, 123); // konteks tes = tenant 1
    }

    public function test_a_job_runs_as_its_own_tenant_and_cannot_reach_another_tenants_shop(): void
    {
        $b = $this->makeTenant('klien-b');
        $accountB = $this->as($b, fn () => $this->account('SHOP-B'));
        $this->fake->addOrder('SHOP-B', $this->orderData('O-B'));

        // Tenant 1 menyebut id toko milik B: toko tidak ditemukan, tidak ada panggilan.
        (new PullChannelOrders(1, $accountB->id))->handle();
        $this->assertSame([], $this->fake->calls);

        // Pekerjaan milik B sendiri berjalan sebagai B.
        $this->as($b, fn () => new PullChannelOrders($b->id, $accountB->id))->handle();
        $this->assertSame(1, $this->fake->callCount('fetchOrders'));
        $this->assertSame(0, ChannelOrder::count());
        $this->assertSame(1, $this->as($b, fn () => ChannelOrder::count()));
    }

    public function test_jobs_for_an_inactive_tenant_are_dropped(): void
    {
        $b = $this->makeTenant('klien-b');
        $accountB = $this->as($b, fn () => $this->account('SHOP-B'));
        $job = $this->as($b, fn () => new PullChannelOrders($b->id, $accountB->id));

        $b->update(['is_active' => false]);
        $job->handle();

        $this->assertSame([], $this->fake->calls);
    }
}
