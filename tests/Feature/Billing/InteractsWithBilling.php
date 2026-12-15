<?php

namespace Tests\Feature\Billing;

use App\Billing\SubscriptionManager;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

trait InteractsWithBilling
{
    protected function makeTenant(string $slug): Tenant
    {
        return Tenant::create(['name' => 'Klien '.$slug, 'slug' => $slug]);
    }

    protected function as(Tenant|int $tenant, callable $callback): mixed
    {
        return app(TenantContext::class)->run($tenant instanceof Tenant ? $tenant->id : $tenant, $callback);
    }

    protected function plan(array $attributes = []): Plan
    {
        static $n = 0;
        $n++;

        return Plan::create($attributes + [
            'code' => 'uji-'.$n,
            'name' => 'Uji '.$n,
            'price_monthly' => 250000,
            'price_yearly' => 2500000,
            'trial_days' => 14,
            'is_active' => true,
        ]);
    }

    protected function manager(): SubscriptionManager
    {
        return app(SubscriptionManager::class);
    }

    protected function subscribe(Tenant $tenant, ?Plan $plan = null, string $cycle = Subscription::CYCLE_MONTHLY): Subscription
    {
        return $this->manager()->startTrial($tenant, $plan ?? $this->plan(), $cycle);
    }

    protected function sub(Tenant $tenant): Subscription
    {
        return $this->as($tenant, fn () => Subscription::query()->with('plan')->firstOrFail());
    }

    protected function advance(Tenant $tenant): array
    {
        return $this->manager()->advance($this->sub($tenant));
    }
}
