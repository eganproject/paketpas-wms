<?php

namespace App\Billing;

use App\Models\ChannelAccount;
use App\Models\Outbound;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Tenancy\TenantContext;

/**
 * Pemakaian tenant dibanding batas paketnya.
 *
 * - Toko: toko marketplace yang belum diputus.
 * - Pengguna: pengguna aktif.
 * - SKU: produk aktif.
 * - Pesanan per bulan: dokumen barang keluar yang dibuat bulan ini.
 *
 * Batas keras (config billing.hard_limits) menolak penambahan baru; pesanan
 * tidak pernah ditolak, hanya diberi peringatan.
 */
class UsageMeter
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FULL = 'full';

    public const OVER = 'over';

    public function __construct(private readonly BillingState $state)
    {
    }

    public function count(int $tenantId, string $metric): int
    {
        return TenantContext::current()->run($tenantId, fn () => match ($metric) {
            'stores' => ChannelAccount::query()->where('status', '!=', ChannelAccount::STATUS_DISCONNECTED)->count(),
            'users' => User::query()->where('is_active', true)->count(),
            'skus' => Product::query()->where('is_active', true)->count(),
            'orders_per_month' => Outbound::query()
                ->where('created_at', '>=', now()->startOfMonth())
                ->where('created_at', '<', now()->startOfMonth()->addMonth())
                ->count(),
        });
    }

    /**
     * @return list<array{metric: string, label: string, used: int, limit: ?int, percent: ?int, level: string, hard: bool}>
     */
    public function report(int $tenantId): array
    {
        $plan = $this->state->subscription($tenantId)?->plan;
        $rows = [];

        foreach (Plan::LIMIT_LABELS as $metric => $label) {
            $used = $this->count($tenantId, $metric);
            $limit = $plan?->limit($metric);
            $rows[] = [
                'metric' => $metric,
                'label' => $label,
                'used' => $used,
                'limit' => $limit,
                'percent' => $limit ? (int) min(999, floor($used * 100 / $limit)) : null,
                'level' => $this->level($used, $limit),
                'hard' => $this->isHard($metric),
            ];
        }

        return $rows;
    }

    /** Baris yang perlu diberi tahu (mendekati, penuh, atau lewat batas). */
    public function warnings(int $tenantId): array
    {
        if ($this->state->subscription($tenantId)?->plan === null) {
            return [];
        }

        return array_values(array_filter($this->report($tenantId), fn (array $row) => $row['level'] !== self::OK));
    }

    public function level(int $used, ?int $limit): string
    {
        if ($limit === null) {
            return self::OK;
        }

        if ($used > $limit) {
            return self::OVER;
        }

        if ($used >= $limit) {
            return self::FULL;
        }

        return $used * 100 >= $limit * (int) config('billing.warn_percent', 80) ? self::WARN : self::OK;
    }

    public function isHard(string $metric): bool
    {
        return in_array($metric, (array) config('billing.hard_limits', []), true);
    }

    /**
     * Tolak penambahan satu lagi bila batas keras paket sudah penuh.
     *
     * @throws PlanLimitReached
     */
    public function assertCanAdd(int $tenantId, string $metric): void
    {
        $subscription = $this->state->subscription($tenantId);
        $limit = $subscription?->plan?->limit($metric);

        if ($limit === null || ! $this->isHard($metric)) {
            return;
        }

        if ($this->count($tenantId, $metric) >= $limit) {
            throw PlanLimitReached::for($subscription->plan->name, Plan::LIMIT_LABELS[$metric], $limit);
        }
    }

    public function subscription(int $tenantId): ?Subscription
    {
        return $this->state->subscription($tenantId);
    }
}
