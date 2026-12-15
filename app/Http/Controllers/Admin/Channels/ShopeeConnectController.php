<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Billing\BillingState;
use App\Billing\TenantReadOnly;
use App\Channels\Exceptions\ChannelException;
use App\Channels\SecretRedactor;
use App\Channels\Shopee\ShopeeConnector;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;

/**
 * Hubungkan toko Shopee ke klien yang sedang login.
 *
 * Callback hanya diterima bila membawa state yang dibuat di sesi pengguna
 * yang sama dan untuk tenant yang sama (mencegah toko orang lain
 * "disuntikkan" lewat tautan callback palsu). State sekali pakai, 15 menit.
 */
class ShopeeConnectController extends Controller implements HasMiddleware
{
    private const SESSION_KEY = 'channels.shopee.connect';

    public static function middleware(): array
    {
        return [new Middleware('can:channels.connect')];
    }

    public function redirect(Request $request, ShopeeConnector $connector): RedirectResponse
    {
        // Klien yang ditangguhkan hanya-baca: tidak boleh menambah toko.
        if (app(BillingState::class)->isReadOnly(TenantContext::current()->id())) {
            return redirect()->route('admin.dashboard')->with('error', TenantReadOnly::MESSAGE);
        }

        $state = Str::random(40);

        $request->session()->put(self::SESSION_KEY, [
            'state' => hash('sha256', $state),
            'tenant_id' => TenantContext::current()->require(),
            'expires_at' => now()->addMinutes(15)->getTimestamp(),
        ]);

        try {
            return redirect()->away($connector->authorizationUrl($state));
        } catch (ChannelException $e) {
            return redirect()->route('admin.dashboard')->with('error', SecretRedactor::message($e));
        }
    }

    public function callback(Request $request, ShopeeConnector $connector): RedirectResponse
    {
        // Klien yang ditangguhkan hanya-baca: tidak boleh menambah toko.
        if (app(BillingState::class)->isReadOnly(TenantContext::current()->id())) {
            return redirect()->route('admin.dashboard')->with('error', TenantReadOnly::MESSAGE);
        }

        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = (string) $request->query('state', '');

        if (! is_array($pending) || $state === ''
            || ! hash_equals((string) ($pending['state'] ?? ''), hash('sha256', $state))
            || (int) ($pending['expires_at'] ?? 0) < now()->getTimestamp()
            || (int) ($pending['tenant_id'] ?? 0) !== TenantContext::current()->require()) {
            return redirect()->route('admin.dashboard')->with('error', 'Tautan otorisasi Shopee tidak sah atau sudah kedaluwarsa. Ulangi hubungkan toko.');
        }

        $code = (string) $request->query('code', '');
        $shopId = $request->query('shop_id');
        $mainAccountId = $request->query('main_account_id');

        if ($code === '') {
            return redirect()->route('admin.dashboard')->with('error', 'Otorisasi Shopee dibatalkan.');
        }

        try {
            $result = $connector->connect(
                $code,
                is_string($shopId) && $shopId !== '' ? $shopId : null,
                is_string($mainAccountId) && $mainAccountId !== '' ? $mainAccountId : null,
            );
        } catch (ChannelException $e) {
            return redirect()->route('admin.dashboard')->with('error', 'Gagal menghubungkan toko Shopee: '.SecretRedactor::message($e));
        }

        $names = collect($result['connected'])->pluck('name')->implode(', ');
        $message = $names !== '' ? "Toko Shopee terhubung: {$names}." : 'Tidak ada toko yang terhubung.';

        if ($result['rejected'] !== []) {
            $message .= ' Toko '.implode(', ', $result['rejected']).' sudah terhubung ke akun Paketpas lain dan dilewati.';
        }

        return redirect()->route($request->user()->can('channels.view') ? 'admin.channels.index' : 'admin.dashboard')
            ->with($result['connected'] === [] ? 'error' : 'success', $message);
    }
}
