<?php

namespace App\Tenancy;

use Illuminate\Auth\EloquentUserProvider;

/**
 * Login dan pemuatan pengguna dari sesi terjadi sebelum tenant diketahui
 * (tenant justru ditentukan dari pengguna). Email unik secara global, jadi
 * pencarian pengguna di sini sengaja tanpa scope tenant.
 */
class TenantAgnosticUserProvider extends EloquentUserProvider
{
    public function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->withoutGlobalScope(TenantScope::class);
    }
}
