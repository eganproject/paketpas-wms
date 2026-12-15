<?php

namespace Database\Seeders;

use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Master barang sengaja tidak di-seed: diisi lewat menu
        // Barang & Stok, baik satu per satu maupun import Excel.
        // Data awal milik tenant #1 (dibuat oleh migrasi tenants).
        app(TenantContext::class)->run(1, fn () => $this->call([
            RolePermissionSeeder::class,
            SupplierSeeder::class,
        ]));
    }
}
