<?php

namespace App\Http\Middleware;

use App\Models\StockApiAllowedIp;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StockApiAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('stock_api.enabled')) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'API_DISABLED', 'message' => 'API stok tidak aktif.',
            ]], 503);
        }

        $tenantId = $this->tenantFor((string) $request->bearerToken());

        if ($tenantId === null) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'UNAUTHORIZED', 'message' => 'Token API tidak valid.',
            ]], 401);
        }

        // Sisa request (cek IP dan controller) berjalan sebagai tenant pemilik
        // token: stok, mutasi, dan daftar IP yang dibaca hanya milik tenant itu.
        return TenantContext::current()->run($tenantId, function () use ($request, $next) {
            if (! StockApiAllowedIp::query()->where('is_active', true)
                ->where('ip_address', $request->ip())->exists()) {
                return response()->json(['success' => false, 'error' => [
                    'code' => 'IP_NOT_ALLOWED', 'message' => 'IP sumber tidak diizinkan.',
                ]], 403);
            }

            return $next($request);
        });
    }

    /**
     * Tenant pemilik token: token per tenant (disimpan sebagai hash), atau
     * token lama dari .env yang melayani satu tenant (bawaan: tenant #1).
     */
    private function tenantFor(string $token): ?int
    {
        if ($token === '') {
            return null;
        }

        if ($tenant = Tenant::findByStockApiToken($token)) {
            return $tenant->id;
        }

        $legacy = (string) config('stock_api.token');

        if ($legacy === '' || ! hash_equals($legacy, $token)) {
            return null;
        }

        // Token lama tetap ikut mati bila tenantnya dinonaktifkan.
        $tenantId = (int) config('stock_api.token_tenant_id', 1);

        return Tenant::query()->whereKey($tenantId)->where('is_active', true)->exists() ? $tenantId : null;
    }
}
