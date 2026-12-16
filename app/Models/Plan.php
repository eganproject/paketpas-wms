<?php

namespace App\Models;

use App\Billing\ModuleAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Paket langganan Paketpas. Global (milik platform), hanya diatur admin
 * platform. Batas null berarti tanpa batas.
 */
class Plan extends Model
{
    /** metrik => kolom batas */
    public const LIMITS = [
        'stores' => 'max_stores',
        'users' => 'max_users',
        'orders_per_month' => 'max_orders_per_month',
        'skus' => 'max_skus',
    ];

    public const LIMIT_LABELS = [
        'stores' => 'Toko marketplace',
        'users' => 'Pengguna',
        'orders_per_month' => 'Pesanan per bulan',
        'skus' => 'SKU',
    ];

    protected $fillable = [
        'code', 'name', 'description', 'price_monthly', 'price_yearly', 'trial_days',
        'max_stores', 'max_users', 'max_orders_per_month', 'max_skus', 'modules', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price_monthly' => 'integer',
            'price_yearly' => 'integer',
            'trial_days' => 'integer',
            'max_stores' => 'integer',
            'max_users' => 'integer',
            'max_orders_per_month' => 'integer',
            'max_skus' => 'integer',
            'modules' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function limit(string $metric): ?int
    {
        $column = self::LIMITS[$metric] ?? null;

        return $column === null ? null : $this->getAttribute($column);
    }

    /**
     * Modul berbayar yang dibuka paket ini (lihat App\Billing\ModuleAccess).
     * Kode yang tidak dikenal diabaikan.
     *
     * @return list<string>
     */
    public function moduleCodes(): array
    {
        return array_values(array_intersect(ModuleAccess::codes(), (array) ($this->modules ?? [])));
    }

    public function includesModule(string $module): bool
    {
        return in_array($module, $this->moduleCodes(), true);
    }

    public function price(string $cycle): int
    {
        return $cycle === Subscription::CYCLE_YEARLY ? (int) $this->price_yearly : (int) $this->price_monthly;
    }

    public function trialDays(): int
    {
        return $this->trial_days ?? (int) config('billing.trial_days', 14);
    }
}
