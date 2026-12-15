<?php

namespace App\Billing;

use App\Models\ChannelAccount;
use App\Models\Product;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Batas keras paket dijaga di model, supaya semua jalan masuk (form, impor,
 * API, aplikasi HP) ikut terjaga: SKU aktif, pengguna aktif, dan toko yang
 * tersambung. Hanya penambahan yang ditolak; data yang sudah ada tidak
 * pernah diubah atau dihapus karena batas.
 */
class PlanLimitGuard
{
    public static function register(): void
    {
        Product::saving(fn (Product $p) => self::check($p, 'skus', self::becomesActive($p, 'is_active')));
        User::saving(fn (User $u) => self::check($u, 'users', self::becomesActive($u, 'is_active')));
        ChannelAccount::saving(fn (ChannelAccount $a) => self::check($a, 'stores', self::storeStartsCounting($a)));
    }

    private static function check(Model $model, string $metric, bool $adds): void
    {
        if (! $adds) {
            return;
        }

        $tenantId = $model->getAttribute('tenant_id') ?? TenantContext::current()->id();

        if ($tenantId !== null) {
            app(UsageMeter::class)->assertCanAdd((int) $tenantId, $metric);
        }
    }

    private static function becomesActive(Model $model, string $flag): bool
    {
        $active = $model->getAttribute($flag) ?? true;

        if (! $model->exists) {
            return (bool) $active;
        }

        return $model->isDirty($flag) && (bool) $active && ! (bool) $model->getOriginal($flag);
    }

    private static function storeStartsCounting(ChannelAccount $account): bool
    {
        $counts = fn (?string $status) => $status !== ChannelAccount::STATUS_DISCONNECTED;

        if (! $account->exists) {
            return $counts($account->status);
        }

        return $account->isDirty('status') && $counts($account->status) && ! $counts($account->getOriginal('status'));
    }
}
