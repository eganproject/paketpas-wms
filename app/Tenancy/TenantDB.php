<?php

namespace App\Tenancy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pengganti DB::table() untuk tabel milik tenant.
 *
 * Query mentah tidak melewati scope Eloquent, jadi setiap DB::table() pada
 * tabel tenant wajib lewat sini: TenantDB::table('shipment_orders as so')
 * otomatis menambah WHERE so.tenant_id = <tenant aktif>.
 */
class TenantDB
{
    public static function table(string $table): Builder
    {
        $alias = preg_split('/\s+as\s+/i', trim($table))[1] ?? trim($table);

        return DB::table($table)->where($alias.'.tenant_id', TenantContext::current()->require());
    }

    public static function id(): int
    {
        return TenantContext::current()->require();
    }
}
