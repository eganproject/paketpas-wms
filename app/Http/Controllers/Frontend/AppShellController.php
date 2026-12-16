<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Menyajikan hasil build Next.js (static export) di bawah /app.
 *
 * Halaman HTML dan berkas navigasi (.txt) disimpan di luar folder publik
 * (storage/frontend) sehingga hanya pengguna yang sudah masuk yang bisa
 * membukanya. Aset statis (/frontend-assets/_next/...) disalin ke
 * public/frontend-assets dan
 * langsung dilayani web server; bila belum ada di sana, controller ini
 * juga bisa mengirimnya.
 */
class AppShellController extends Controller
{
    protected const TYPES = [
        'html' => 'text/html; charset=UTF-8',
        'txt' => 'text/x-component; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'css' => 'text/css; charset=UTF-8',
        'json' => 'application/json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'webmanifest' => 'application/manifest+json',
    ];

    public static function root(): string
    {
        return (string) config('frontend.root', storage_path('frontend'));
    }

    /** True bila tampilan baru dipilih dan hasil build-nya sudah terpasang. */
    public static function preferred(): bool
    {
        return config('frontend.ui', 'next') === 'next' && static::installed();
    }

    /** True bila hasil build tampilan baru sudah terpasang. */
    public static function installed(): bool
    {
        return is_file(static::root().DIRECTORY_SEPARATOR.'index.html');
    }

    /**
     * Alamat tampilan baru untuk halaman admin ini (sama dengan adminToApp
     * di frontend/src/lib/routes.ts): /admin/products/5/edit → /app/products/detail/edit?id=5.
     */
    public static function appUrlFor(string $adminPath, array $query = []): string
    {
        $segments = array_values(array_filter(explode('/', trim(preg_replace('#^/?admin#', '', $adminPath), '/'))));
        $out = [];
        $id = null;

        foreach ($segments as $segment) {
            if ($id === null && preg_match('/^(\d+|\d{4}-\d{2}-\d{2})$/', $segment)) {
                $id = $segment;
                $out[] = 'detail';
            } else {
                $out[] = $segment;
            }
        }

        if ($id !== null) {
            $query['id'] = $id;
        }

        $path = '/app'.($out ? '/'.implode('/', $out) : '');

        return $query ? $path.'?'.http_build_query($query) : $path;
    }

    /** Halaman pertama setelah masuk: /app bila tersedia, selain itu /admin. */
    public static function home(): string
    {
        return static::preferred() ? '/app' : route('admin.dashboard', absolute: false);
    }

    public function __invoke(Request $request, ?string $path = null): Response|BinaryFileResponse
    {
        $root = realpath(static::root());

        if ($root === false || ! is_file($root.'/index.html')) {
            return response(
                'Tampilan baru belum dibangun. Jalankan langkah build di DEPLOY.md bagian 17, atau buka /admin.',
                503,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            );
        }

        $path = trim((string) $path, '/');
        $file = $this->resolve($root, $path);

        if ($file === null) {
            $file = $root.'/404.html';

            return $this->send($file, is_file($file) ? 404 : 404);
        }

        return $this->send($file, 200);
    }

    protected function resolve(string $root, string $path): ?string
    {
        if ($path === '') {
            return $root.'/index.html';
        }

        if (str_contains($path, "\0") || str_contains($path, '..')) {
            return null;
        }

        $candidates = pathinfo($path, PATHINFO_EXTENSION) !== ''
            ? [$path]
            : [$path.'.html', $path.'/index.html'];

        foreach ($candidates as $candidate) {
            $full = realpath($root.'/'.$candidate);

            if ($full !== false && is_file($full) && str_starts_with($full, $root.DIRECTORY_SEPARATOR)) {
                return $full;
            }
        }

        return null;
    }

    protected function send(string $file, int $status): Response|BinaryFileResponse
    {
        if (! is_file($file)) {
            return response('Halaman tidak ditemukan.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $extension = pathinfo($file, PATHINFO_EXTENSION);
        $type = self::TYPES[$extension] ?? 'application/octet-stream';
        $immutable = str_contains($file, DIRECTORY_SEPARATOR.'_next'.DIRECTORY_SEPARATOR.'static'.DIRECTORY_SEPARATOR);

        if ($status !== 200 || in_array($extension, ['html', 'txt'], true)) {
            return response((string) file_get_contents($file), $status, [
                'Content-Type' => $type,
                'Cache-Control' => 'no-cache, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->file($file, [
            'Content-Type' => $type,
            'Cache-Control' => $immutable ? 'public, max-age=31536000, immutable' : 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
