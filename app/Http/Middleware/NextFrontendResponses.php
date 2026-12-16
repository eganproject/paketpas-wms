<?php

namespace App\Http\Middleware;

use App\Support\Frontend\ViewDataSerializer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jembatan tampilan Next.js (/app) ke controller admin yang sudah ada.
 *
 * Permintaan dari tampilan baru membawa header `X-Paketpas-Client: next`.
 * Controller tetap berjalan persis seperti untuk halaman Blade (validasi,
 * hak akses, scope tenant, mode hanya-baca), lalu jawabannya diubah:
 *
 *  - view Blade      → 200 {view, data, flash}
 *  - redirect        → 200 {redirect, flash}
 *  - redirect + galat → 422 {message, errors, flash}
 *  - JSON / unduhan  → apa adanya
 *
 * Tanpa header itu, tidak ada yang berubah: halaman Blade tetap jalan.
 */
class NextFrontendResponses
{
    public const HEADER = 'X-Paketpas-Client';

    public const CLIENT = 'next';

    /** Kunci flash yang dipakai controller untuk pesan ke pengguna. */
    protected const FLASH_SKIP = ['errors', '_old_input'];

    /** Kunci sesi untuk pesan flash yang menunggu dibaca tampilan Next.js. */
    public const CARRIED_FLASH = '_next_flash';

    /**
     * Halaman pengalih (alamat lama /admin/... dibuka langsung di peramban,
     * mis. sesudah kembali dari otorisasi Shopee) memakai pesan flash dari
     * permintaan sebelumnya. Pesan itu disimpan sampai halaman Next.js
     * mengambil datanya, supaya tidak hilang di tengah jalan.
     */
    public static function carryFlashToApp(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $session = $request->session();
        $keys = array_diff((array) $session->get('_flash.old', []), self::FLASH_SKIP);
        $carried = (array) $session->get(self::CARRIED_FLASH, []);

        foreach ($keys as $key) {
            $carried[$key] = $session->get($key);
        }

        if ($carried !== []) {
            $session->put(self::CARRIED_FLASH, $carried);
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! static::wantsNext($request)) {
            return $next($request);
        }

        // Galat validasi, belum login, dan 403 dijawab JSON, bukan redirect.
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);
        $response->headers->set('Vary', trim(($response->headers->get('Vary') ? $response->headers->get('Vary').', ' : '').self::HEADER));

        if ($response instanceof JsonResponse || ! method_exists($response, 'getOriginalContent') && ! $response instanceof RedirectResponse) {
            return $this->noStore($response);
        }

        if ($response instanceof RedirectResponse) {
            return $this->redirect($request, $response);
        }

        $original = $response->getOriginalContent();

        if ($original instanceof View) {
            return $this->noStore(new JsonResponse([
                'view' => $original->name(),
                'data' => $this->serializer($request)->viewData($original->getData()),
                'flash' => $this->pullFlash($request),
            ], $response->getStatusCode()));
        }

        return $response;
    }

    public static function wantsNext(Request $request): bool
    {
        return $request->headers->get(self::HEADER) === self::CLIENT;
    }

    protected function redirect(Request $request, RedirectResponse $response): JsonResponse
    {
        $flash = $this->pullFlash($request);
        $target = $this->relative($response->getTargetUrl());
        $errors = $this->pullErrors($request);

        if ($errors !== null) {
            return $this->noStore(new JsonResponse([
                'message' => $errors->first() ?: 'Data belum benar.',
                'errors' => $errors->toArray(),
                'redirect' => $target,
                'flash' => $flash,
            ], 422));
        }

        return $this->noStore(new JsonResponse([
            'redirect' => $target,
            'flash' => $flash,
        ]));
    }

    /**
     * Pesan flash (success, error, dan lainnya) diambil sekarang supaya tidak
     * muncul lagi di permintaan berikutnya.
     *
     * @return array<string, mixed>
     */
    protected function pullFlash(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $session = $request->session();
        $keys = array_diff((array) $session->get('_flash.new', []), self::FLASH_SKIP);
        $flash = [];

        foreach ($keys as $key) {
            $flash[$key] = $session->get($key);
            $session->forget($key);
        }

        $session->put('_flash.new', array_values(array_intersect((array) $session->get('_flash.new', []), self::FLASH_SKIP)));

        // Pesan yang dibawa dari halaman pengalih /admin → /app (lihat carryFlashToApp).
        $flash = array_merge((array) $session->pull(self::CARRIED_FLASH, []), $flash);

        return $this->serializer($request)->viewData($flash);
    }

    protected function pullErrors(Request $request): ?MessageBag
    {
        if (! $request->hasSession()) {
            return null;
        }

        $session = $request->session();
        $bag = $session->get('errors');

        $session->forget(['errors', '_old_input']);
        $session->put('_flash.new', []);

        if ($bag instanceof ViewErrorBag && $bag->any()) {
            return $bag->getBag('default');
        }

        return $bag instanceof MessageBag && $bag->any() ? $bag : null;
    }

    /** Alamat redirect tanpa nama host, misalnya /admin/products/5. */
    protected function relative(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['path'])) {
            return '/';
        }

        $own = parse_url(config('app.url'), PHP_URL_HOST);
        $requestHost = request()->getHost();

        if (isset($parts['host']) && ! in_array($parts['host'], array_filter([$own, $requestHost]), true)) {
            // Tujuan di luar aplikasi (misalnya halaman izin Shopee).
            return $url;
        }

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    protected function serializer(Request $request): ViewDataSerializer
    {
        return new ViewDataSerializer($request->user(), $request->route()?->getName());
    }

    protected function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
