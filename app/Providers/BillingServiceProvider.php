<?php

namespace App\Providers;

use App\Billing\BillingState;
use App\Billing\PlanLimitGuard;
use App\Models\Subscription;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: worker antrean mengosongkan cache ini tiap job, jadi status
        // tangguh/aktif dari proses lain tidak basi.
        $this->app->scoped(BillingState::class);
    }

    public function boot(): void
    {
        $forget = fn (Subscription $s) => $this->app->make(BillingState::class)->forget((int) $s->tenant_id);
        Subscription::saved($forget);
        Subscription::deleted($forget);

        PlanLimitGuard::register();
    }
}
