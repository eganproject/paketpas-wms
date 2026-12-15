<?php

namespace Tests;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Relasi yang dimuat satu per satu di dalam daftar (N+1) langsung
        // menggagalkan tes, jadi halaman yang mulai lambat ketahuan sebelum
        // sampai ke gudang.
        Model::preventLazyLoading();

        // Tes lama ditulis untuk satu klien: tanpa pengguna login, data
        // dibaca/ditulis sebagai tenant #1 (dibuat oleh migrasi). Tes isolasi
        // tenant memakai TenantContext::run() untuk tenant lain.
        $this->app->make(TenantContext::class)->setFallback(1);
    }
}
