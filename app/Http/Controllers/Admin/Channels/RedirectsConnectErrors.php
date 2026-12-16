<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Platform\MarketplaceCredentials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Galat saat menghubungkan toko kembali ke halaman Toko Marketplace (bukan
 * beranda), dengan pesan yang tetap tampil di halaman itu, bukan hanya
 * notifikasi kecil yang hilang sendiri.
 */
trait RedirectsConnectErrors
{
    protected function connectFailed(Request $request, string $message): RedirectResponse
    {
        if ($request->user()?->can('channels.view')) {
            return redirect()->route('admin.channels.index')->with('channel_error', $message);
        }

        return redirect()->route('admin.dashboard')->with('error', $message);
    }

    /**
     * Kunci app partner belum lengkap: admin platform diarahkan ke halaman
     * pengisiannya, klien diberi tahu bahwa ini urusan admin Paketpas.
     */
    protected function credentialsMissing(Request $request, string $channel, string $title): ?RedirectResponse
    {
        $missing = app(MarketplaceCredentials::class)->missing($channel);

        if ($missing === []) {
            return null;
        }

        if ($request->user()?->can('platform.marketplace')) {
            return redirect()->route('admin.platform.marketplace-credentials.index')->with('error',
                "Isi dulu kunci {$title} yang belum ada: ".implode(', ', $missing).'. Setelah itu tombol hubungkan toko bisa dipakai.');
        }

        return $this->connectFailed($request, self::credentialsMissingMessage($title));
    }

    public static function credentialsMissingMessage(string $title): string
    {
        return "Hubungkan toko {$title} belum bisa dipakai karena admin Paketpas belum mengisi kunci aplikasi {$title}. Hubungi admin Paketpas.";
    }
}
