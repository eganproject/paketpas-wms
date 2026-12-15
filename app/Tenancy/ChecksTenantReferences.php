<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Kunci asing ke tabel milik tenant (mis. product_id, channel_account_id)
 * harus menunjuk baris milik tenant yang SAMA. Basis data hanya memastikan
 * barisnya ada, bukan pemiliknya, jadi diperiksa di sini setiap simpan.
 *
 * Model pemakai mendeklarasikan:
 *   protected static array $tenantReferences = ['product_id' => Product::class];
 */
trait ChecksTenantReferences
{
    public static function bootChecksTenantReferences(): void
    {
        static::saving(function (Model $model) {
            // Baris baru baru diberi tenant_id saat "creating" (setelah "saving").
            $tenantId = $model->getAttribute('tenant_id') ?? TenantContext::current()->require();

            foreach (static::$tenantReferences as $column => $related) {
                $value = $model->getAttribute($column);

                if ($value === null || ! $model->isDirty($column)) {
                    continue;
                }

                $owned = $related::query()
                    ->withoutGlobalScope(TenantScope::class)
                    ->whereKey($value)
                    ->where('tenant_id', $tenantId)
                    ->exists();

                if (! $owned) {
                    throw new LogicException("{$column} menunjuk data milik tenant lain atau tidak ada.");
                }
            }
        });
    }
}
