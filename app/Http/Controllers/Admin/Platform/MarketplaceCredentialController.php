<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Channels\Shopee\ShopeeDriver;
use App\Http\Controllers\Controller;
use App\Models\PlatformSettingChange;
use App\Platform\MarketplaceCredentials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Kunci app partner Shopee & TikTok Shop (Open Platform / Partner Center).
 * Global untuk seluruh aplikasi, jadi hanya admin platform; Super Admin
 * sebuah klien pun ditolak (lihat AppServiceProvider::isPlatformAbility).
 *
 * Rahasia tidak pernah dikirim balik ke halaman: yang tampil hanya
 * "sudah diisi" beserta sumbernya. Kolom rahasia yang dibiarkan kosong
 * berarti "tidak diubah"; untuk menghapusnya ada centang Kosongkan.
 */
class MarketplaceCredentialController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:platform.marketplace')];
    }

    public function index(MarketplaceCredentials $credentials): View
    {
        $fields = [];

        foreach (MarketplaceCredentials::FIELDS as $key => $field) {
            $source = $credentials->source($key);
            $fields[$field['channel']][$key] = $field + [
                'name' => self::inputName($key),
                'source' => $source,
                // Nilai bukan rahasia boleh tampil; rahasia tidak pernah.
                'value' => $field['secret'] ? null : ($source === MarketplaceCredentials::SOURCE_DATABASE ? $credentials->string($key) : ''),
                'env_value' => $field['secret'] ? null : (string) config($key),
            ];
        }

        $changes = PlatformSettingChange::query()
            ->with('user:id,name,email')
            ->latest('id')
            ->limit(15)
            ->get();

        $updated = PlatformSettingChange::query()
            ->with('user:id,name,email')
            ->whereIn('id', PlatformSettingChange::query()->selectRaw('MAX(id)')->groupBy('key'))
            ->get()
            ->keyBy('key');

        return view('admin.platform.marketplace-credentials.index', [
            'fields' => $fields,
            'updated' => $updated,
            'changes' => $changes,
            'missing' => ['shopee' => $credentials->missing('shopee'), 'tiktok_shop' => $credentials->missing('tiktok_shop')],
            'urls' => self::registrationUrls($credentials),
        ]);
    }

    public function update(Request $request, string $channel, MarketplaceCredentials $credentials): RedirectResponse
    {
        $keys = array_keys(array_filter(MarketplaceCredentials::FIELDS, fn (array $f) => $f['channel'] === $channel));
        $rules = [];

        foreach ($keys as $key) {
            $name = self::inputName($key);
            $rules[$name] = match ($key) {
                'shopee.environment' => ['nullable', 'in:live,sandbox'],
                'shopee.partner_id' => ['nullable', 'digits_between:1,20'],
                default => ['nullable', 'string', 'max:255', 'regex:/^\S+$/'],
            };
            $rules['clear.'.$name] = ['nullable', 'boolean'];
        }

        $data = $request->validate($rules, [
            'regex' => 'Kunci tidak boleh berisi spasi.',
            'digits_between' => 'Partner ID hanya angka.',
        ]);

        $changed = [];

        foreach ($keys as $key) {
            $name = self::inputName($key);
            $field = MarketplaceCredentials::FIELDS[$key];
            $value = $data[$name] ?? null;

            if ($field['secret']) {
                // Kosong = tidak diubah. Menghapus hanya lewat centang.
                if ($request->boolean('clear.'.$name)) {
                    $value = null;
                } elseif (blank($value)) {
                    continue;
                }
            }

            if ($credentials->put($key, $value, $request->user(), $request->ip())) {
                $changed[] = $field['label'];
            }
        }

        $title = $channel === 'shopee' ? 'Shopee' : 'TikTok Shop';

        return redirect()->route('admin.platform.marketplace-credentials.index')->with('success', $changed === []
            ? "Tidak ada kunci {$title} yang berubah."
            : "Kunci {$title} disimpan: ".implode(', ', $changed).'.');
    }

    /** Nama kolom formulir, mis. shopee.partner_key -> shopee_partner_key. */
    public static function inputName(string $key): string
    {
        return str_replace('.', '_', $key);
    }

    /**
     * Alamat yang didaftarkan di console Shopee & Partner Center TikTok.
     *
     * @return array<string, array<string, string>>
     */
    public static function registrationUrls(MarketplaceCredentials $credentials): array
    {
        $shopeeRedirect = (string) (config('shopee.redirect_url') ?: route('admin.channels.shopee.callback'));

        return [
            'shopee' => [
                'Redirect URL (callback otorisasi)' => $shopeeRedirect,
                'Redirect URL Domain' => (string) parse_url($shopeeRedirect, PHP_URL_SCHEME).'://'.parse_url($shopeeRedirect, PHP_URL_HOST),
                'Live Push URL' => app(ShopeeDriver::class)->webhookUrls()[0],
            ],
            'tiktok_shop' => [
                'Redirect URL (callback otorisasi)' => route('admin.channels.tiktok_shop.callback'),
                'Webhook URL' => route('channels.webhook', ['channel' => 'tiktok_shop']),
            ],
        ];
    }
}
