<?php

namespace App\Channels\TiktokShop;

use App\Channels\Data\CredentialSet;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Models\ChannelAccount;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Menghubungkan toko TikTok Shop ke tenant yang sedang aktif:
 *   1. Pengguna diarahkan ke halaman otorisasi TikTok Shop (service_id).
 *   2. TikTok kembali ke callback (alamat di Partner Center) dengan code.
 *   3. code ditukar ke access token + refresh token; satu otorisasi
 *      (open_id) bisa mencakup beberapa toko, semuanya memakai token sama.
 *   4. Daftar toko (/authorization/shops) memberi id, cipher, nama, region.
 *
 * Satu toko hanya milik satu klien: toko yang sudah terhubung ke tenant
 * lain ditolak (webhook diarahkan ke tenant dari id toko).
 */
class TiktokShopConnector
{
    public function __construct(private readonly TiktokShopDriver $driver) {}

    public function authorizationUrl(string $state): string
    {
        return $this->driver->client()->authorizationUrl($state);
    }

    /**
     * @return array{connected: list<ChannelAccount>, rejected: list<string>}
     *                                                                        rejected = id toko yang sudah milik klien lain
     */
    public function connect(#[\SensitiveParameter] string $code): array
    {
        $tenantId = TenantContext::current()->require();
        $client = $this->driver->client();

        $token = $client->token('authorized_code', $code);
        $credentials = TiktokShopDriver::credentialsFrom($token);
        $openId = filled($token['open_id'] ?? null) ? mb_substr((string) $token['open_id'], 0, 100) : null;

        $shops = array_values(array_filter(
            $client->request('GET', '/authorization/shops', (string) $credentials->secrets()['access_token'])['shops'] ?? [],
            fn ($shop) => is_array($shop) && filled($shop['id'] ?? null) && filled($shop['cipher'] ?? null),
        ));

        if ($shops === []) {
            throw new ChannelPermanentError('TikTok Shop tidak mengembalikan toko apa pun untuk otorisasi ini.');
        }

        $connected = [];
        $rejected = [];
        $context = TenantContext::current();

        foreach ($shops as $shop) {
            $id = mb_substr((string) $shop['id'], 0, 64);

            $owner = $context->withoutTenancy(fn () => ChannelAccount::query()
                ->where('channel', 'tiktok_shop')
                ->where('environment', 'live')
                ->where('external_shop_id', $id)
                ->value('tenant_id'));

            if ($owner !== null && (int) $owner !== $tenantId) {
                $rejected[] = $id;

                continue;
            }

            try {
                $connected[] = $this->save($id, $shop, $openId, $credentials);
            } catch (UniqueConstraintViolationException) {
                // Klien lain menghubungkan toko yang sama pada saat bersamaan.
                $rejected[] = $id;
            }
        }

        return ['connected' => $connected, 'rejected' => $rejected];
    }

    /** @param  array<string, mixed>  $shop */
    private function save(string $id, array $shop, ?string $openId, CredentialSet $credentials): ChannelAccount
    {
        return DB::transaction(function () use ($id, $shop, $openId, $credentials) {
            $account = ChannelAccount::query()->firstOrNew([
                'channel' => 'tiktok_shop',
                'environment' => 'live',
                'external_shop_id' => $id,
            ]);

            $name = filled($shop['name'] ?? null) ? mb_substr((string) $shop['name'], 0, 255) : null;
            $region = filled($shop['region'] ?? null) ? mb_substr((string) $shop['region'], 0, 8) : null;

            $account->fill(array_filter([
                'name' => $name ?? ($account->name ?: 'Toko TikTok '.$id),
                'region' => $region,
                'is_active' => true,
            ], fn ($v) => $v !== null));
            // Gabung dengan settings lama (mis. listings_resume, warehouse_id).
            $account->settings = array_merge($account->settings ?? [], array_filter([
                'shop_cipher' => mb_substr((string) $shop['cipher'], 0, 255),
                'shop_code' => filled($shop['code'] ?? null) ? mb_substr((string) $shop['code'], 0, 64) : null,
                'open_id' => $openId,
                'seller_type' => filled($shop['seller_type'] ?? null) ? mb_substr((string) $shop['seller_type'], 0, 40) : null,
            ], fn ($v) => $v !== null));
            $account->forceFill(['connected_at' => now(), 'last_error' => null, 'consecutive_failures' => 0, 'throttled_until' => null]);
            $account->save();

            return $account->storeCredentials($credentials);
        });
    }
}
