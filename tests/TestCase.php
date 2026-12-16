<?php

namespace Tests;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\LoggedExceptionCollection;
use Tests\Support\PageTestResponse;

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

    /**
     * Isi halaman admin di tes = data yang dikirim ke tampilan Next.js
     * (lihat Tests\Support\PageTestResponse).
     */
    protected function createTestResponse($response, $request)
    {
        return tap(PageTestResponse::fromBaseResponse($response, $request), function ($response) {
            $response->withExceptions(
                $this->app->bound(LoggedExceptionCollection::class)
                    ? $this->app->make(LoggedExceptionCollection::class)
                    : new LoggedExceptionCollection
            );
        });
    }
}
