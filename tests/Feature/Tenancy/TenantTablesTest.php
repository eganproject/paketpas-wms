<?php

namespace Tests\Feature\Tenancy;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Penjaga untuk tabel dan model baru: tabel tanpa tenant_id yang tidak
 * tercatat sebagai global, atau model milik klien tanpa BelongsToTenant,
 * langsung menggagalkan tes.
 */
class TenantTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_table_is_either_tenant_owned_or_explicitly_global(): void
    {
        $tables = collect(Schema::getTables())->pluck('name')
            ->reject(fn ($t) => str_starts_with($t, 'sqlite_'));

        foreach ($tables as $table) {
            $hasTenant = Schema::hasColumn($table, 'tenant_id');

            if ($hasTenant) {
                $this->assertContains($table, TenantTables::ALL, "Tabel {$table} punya tenant_id tetapi tidak ada di TenantTables::ALL.");
            } else {
                $this->assertContains($table, TenantTables::GLOBAL, "Tabel {$table} tidak punya tenant_id dan tidak tercatat sebagai global.");
            }
        }

        foreach (TenantTables::ALL as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), "Tabel {$table} belum punya tenant_id.");
        }
    }

    public function test_every_model_of_a_tenant_table_uses_belongs_to_tenant(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            $model = new $class;

            if (in_array($model->getTable(), TenantTables::ALL, true)) {
                $this->assertContains(BelongsToTenant::class, class_uses_recursive($class), "{$class} belum memakai BelongsToTenant.");
            }
        }
    }
}
