<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Membatasi setiap query model ke tenant yang aktif. Tanpa tenant aktif,
 * query sengaja tidak mengembalikan apa pun (fail-closed).
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = TenantContext::current();

        if ($context->isBypassed()) {
            return;
        }

        $tenantId = $context->id();

        if ($tenantId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
