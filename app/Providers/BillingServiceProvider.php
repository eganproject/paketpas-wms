<?php

namespace App\Providers;

use App\Billing\BillingState;
use App\Billing\ModuleAccess;
use App\Billing\PlanLimitGuard;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: worker antrean mengosongkan cache ini tiap job, jadi status
        // tangguh/aktif dari proses lain tidak basi.
        $this->app->scoped(BillingState::class);
        $this->app->scoped(ModuleAccess::class);
    }

    public function boot(): void
    {
        $forget = fn (Subscription $s) => $this->app->make(BillingState::class)->forget((int) $s->tenant_id);
        Subscription::saved($forget);
        Subscription::deleted($forget);

        // Isi paket (modul, batas) berubah: langganan yang diingat ikut basi.
        $forgetAll = function () {
            $this->app->make(BillingState::class)->forget();
            $this->app->make(ModuleAccess::class)->forget();
        };
        Plan::saved($forgetAll);
        Plan::deleted($forgetAll);

        // Setelan modul manual per klien berubah.
        $forgetTenant = fn (Tenant $t) => $this->app->make(ModuleAccess::class)->forget((int) $t->id);
        Tenant::saved($forgetTenant);
        Tenant::deleted($forgetTenant);

        PlanLimitGuard::register();
    }
}
