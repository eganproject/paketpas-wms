<?php

namespace App\Billing;

use App\Models\Subscription;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;

/**
 * Langganan per tenant, diingat selama satu request/perintah supaya
 * pemeriksaan batas dan mode baca-saja tidak menanyai database berulang.
 * Dikosongkan otomatis setiap kali langganan disimpan.
 */
class BillingState
{
    /** @var array<int, Subscription|false> */
    private array $subscriptions = [];

    public function subscription(?int $tenantId): ?Subscription
    {
        if ($tenantId === null) {
            return null;
        }

        if (! array_key_exists($tenantId, $this->subscriptions)) {
            $subscription = TenantContext::current()->withoutTenancy(fn () => Subscription::query()
                ->withoutGlobalScope(TenantScope::class)
                ->with('plan')
                ->where('tenant_id', $tenantId)
                ->first());

            $this->subscriptions[$tenantId] = $subscription ?? false;
        }

        return $this->subscriptions[$tenantId] ?: null;
    }

    /** Tenant hanya boleh membaca: langganan ditangguhkan atau berhenti. */
    public function isReadOnly(?int $tenantId): bool
    {
        return (bool) $this->subscription($tenantId)?->isReadOnly();
    }

    public function forget(?int $tenantId = null): void
    {
        if ($tenantId === null) {
            $this->subscriptions = [];
        } else {
            unset($this->subscriptions[$tenantId]);
        }
    }
}
