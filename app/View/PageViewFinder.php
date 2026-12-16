<?php

namespace App\View;

use Illuminate\View\FileViewFinder;
use InvalidArgumentException;

/**
 * Halaman admin tidak lagi punya berkas Blade: tampilannya ada di Next.js
 * (/app). Controller tetap memanggil view('admin.x', $data) karena nama view
 * dan datanya adalah kontrak dengan halaman Next (lihat
 * NextFrontendResponses dan frontend/PORTING.md).
 *
 * Nama view halaman yang berkasnya tidak ada diarahkan ke satu halaman
 * pengalih kecil (resources/views/app-redirect.blade.php). Untuk tampilan
 * Next, data view diubah jadi JSON sebelum dikirim; peramban yang membuka
 * alamat /admin/... langsung dibawa ke halaman /app yang sama.
 *
 * Berkas Blade yang masih ada (login, PDF, landing) tetap dipakai apa adanya.
 */
class PageViewFinder extends FileViewFinder
{
    /** Awalan nama view halaman yang dilayani Next.js. */
    public const PAGE_PREFIXES = ['admin.', 'profile.'];

    public const REDIRECT_VIEW = 'app-redirect';

    public function find($name)
    {
        try {
            return parent::find($name);
        } catch (InvalidArgumentException $e) {
            if (! static::isPage($name)) {
                throw $e;
            }

            return $this->views[$name] = parent::find(self::REDIRECT_VIEW);
        }
    }

    public static function isPage(string $name): bool
    {
        foreach (self::PAGE_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
