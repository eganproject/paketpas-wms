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

    /**
     * Sesi yang sudah login ikut berhenti begitu tenantnya dinonaktifkan:
     * pengguna dari sesi atau cookie "ingat saya" tidak dimuat lagi.
     * Login baru (retrieveByCredentials) sengaja tidak difilter di sini,
     * supaya halaman login bisa menyebut alasannya.
     */
    public function retrieveById($identifier)
    {
        return $this->onlyActiveTenant(parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        return $this->onlyActiveTenant(parent::retrieveByToken($identifier, $token));
    }

    private function onlyActiveTenant($user)
    {
        return $user && method_exists($user, 'belongsToActiveTenant') && ! $user->belongsToActiveTenant()
            ? null
            : $user;
    }
}
