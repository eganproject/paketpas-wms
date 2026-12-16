<?php

use App\Providers\AccountingServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\BillingServiceProvider;

return [
    AppServiceProvider::class,
    BillingServiceProvider::class,
    AccountingServiceProvider::class,
];
