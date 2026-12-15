<?php

namespace App\Http\Middleware;

use App\Billing\BillingState;
use App\Billing\TenantReadOnly;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Langganan ditangguhkan atau berhenti: pengguna tetap bisa login dan
 * melihat semua datanya, tetapi tidak bisa menambah atau mengubah apa pun.
 * Pengecualian: keluar, profil/sandi, halaman Langganan (untuk bayar), dan
 * absen karyawan (mesin absen maupun HP), supaya catatan kehadiran tidak
 * hilang selama ditangguhkan.
 */
class EnsureTenantWritable
{
    /** Rute yang tetap boleh menulis saat hanya baca. */
    public const ALLOWED = [
        'logout', 'login', 'password.*', 'profile.*', 'verification.*',
        'admin.billing.*', 'admin.platform.*',
        'mobile.login', 'mobile.logout', 'mobile.absen.store',
    ];

    public function __construct(private readonly BillingState $state) {}

    public function handle(Request $request, Closure $next, ?string $guard = null): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $user = $request->user($guard);

        if ($user === null || ! $this->state->isReadOnly($user->tenant_id)) {
            return $next($request);
        }

        if ($request->route()?->named(...self::ALLOWED)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => TenantReadOnly::MESSAGE, 'read_only' => true], 423);
        }

        return redirect()->back()->with('error', TenantReadOnly::MESSAGE);
    }
}
