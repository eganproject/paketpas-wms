<?php

namespace App\Console\Commands;

use App\Billing\SubscriptionManager;
use App\Models\Subscription;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Console\Command;
use Throwable;

/**
 * Langkah harian langganan semua tenant: terbitkan invoice, gulirkan
 * periode, tandai menunggak, tangguhkan, hentikan. Dijadwalkan hanya bila
 * BILLING_SCHEDULER_ENABLED=true; boleh dijalankan manual kapan saja.
 */
class RunBilling extends Command
{
    protected $signature = 'billing:run {--tenant= : Hanya satu tenant (id)}';

    protected $description = 'Jalankan perpanjangan, invoice, tunggakan dan penangguhan langganan';

    public function handle(SubscriptionManager $manager, TenantContext $context): int
    {
        $subscriptions = $context->withoutTenancy(fn () => Subscription::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('status', [Subscription::TRIALING, Subscription::ACTIVE, Subscription::PAST_DUE])
            ->when($this->option('tenant'), fn ($q, $id) => $q->where('tenant_id', (int) $id))
            ->orderBy('id')
            ->get());

        $failed = 0;

        foreach ($subscriptions as $subscription) {
            try {
                $done = $manager->advance($subscription);
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("tenant {$subscription->tenant_id}: {$e->getMessage()}");

                continue;
            }

            if ($done !== []) {
                $this->line("tenant {$subscription->tenant_id}: ".implode(', ', $done));
            }
        }

        $this->info("{$subscriptions->count()} langganan diperiksa.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
