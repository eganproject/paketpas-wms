<?php

namespace App\Http\Middleware;

use App\Billing\ModuleAccess;
use App\Models\AttendanceDevice;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mesin fingerprint tidak login. Tenant diambil dari nomor seri mesin yang
 * terdaftar (nomor seri unik di seluruh Paketpas), lalu sisa request berjalan
 * sebagai tenant itu. Mesin tak dikenal: request berjalan tanpa tenant dan
 * controller menolaknya seperti biasa.
 */
class ResolveTenantFromAttendanceDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $serial = strtoupper(trim((string) ($request->query('SN') ?? $request->query('sn'))));

        $tenantId = $serial === '' ? null : AttendanceDevice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('serial_number', $serial)
            ->where('is_active', true)
            // Mesin milik tenant nonaktif diperlakukan seperti mesin tak dikenal.
            ->whereIn('tenant_id', Tenant::query()->where('is_active', true)->select('id'))
            ->value('tenant_id');

        // Paket klien tanpa modul Absensi & Karyawan: mesinnya diperlakukan
        // seperti mesin tak dikenal (ditolak), tap tidak disimpan.
        if ($tenantId === null || ! app(ModuleAccess::class)->enabled((int) $tenantId, ModuleAccess::ATTENDANCE)) {
            return $next($request);
        }

        return TenantContext::current()->run((int) $tenantId, fn () => $next($request));
    }
}
