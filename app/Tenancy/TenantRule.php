<?php

namespace App\Tenancy;

use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Rule;

/**
 * Aturan validasi exists/unique yang dibatasi ke tenant aktif.
 *
 * "exists:products,id" biasa membaca seluruh tabel, sehingga id barang milik
 * klien lain dianggap sah. "unique:products,sku" biasa menolak SKU yang
 * dipakai klien lain. Keduanya harus lewat sini.
 */
class TenantRule
{
    public static function exists(string $table, string $column = 'id'): Exists
    {
        return Rule::exists($table, $column)->where('tenant_id', TenantContext::current()->require());
    }

    public static function unique(string $table, string $column = 'NULL'): Unique
    {
        return Rule::unique($table, $column)->where('tenant_id', TenantContext::current()->require());
    }
}
