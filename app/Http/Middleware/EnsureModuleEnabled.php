<?php

namespace App\Http\Middleware;

use App\Billing\ModuleAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menutup rute milik modul berbayar (mis. Absensi & Karyawan) bagi klien
 * yang paketnya tidak menyertakan modul itu. Dipasang di grup rute web
 * maupun API HP: `module:attendance` atau `module:attendance,mobile`.
 *
 * Gagal-tertutup: tanpa pengguna atau tanpa tenant, permintaan ditolak.
 * Data modul tidak disentuh.
 */
class EnsureModuleEnabled
{
    public function __construct(private readonly ModuleAccess $modules) {}

    public static function message(string $module): string
    {
        return 'Fitur '.ModuleAccess::label($module).' tidak termasuk paket langganan Anda. '
            .'Hubungi admin Paketpas untuk mengganti paket.';
    }

    public function handle(Request $request, Closure $next, string $module, ?string $guard = null): Response
    {
        $user = $request->user($guard);

        if ($user !== null && $this->modules->enabled($user->tenant_id, $module)) {
            return $next($request);
        }

        $message = self::message($module);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => $message, 'module_disabled' => $module], 403);
        }

        abort(403, $message);
    }
}
