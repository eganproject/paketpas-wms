<?php

namespace App\Channels\Shopee;

use App\Channels\Data\CredentialSet;
use App\Channels\Exceptions\ChannelException;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\SecretRedactor;
use App\Models\ChannelAccount;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Menghubungkan toko Shopee ke tenant yang sedang aktif:
 *   1. Pengguna diarahkan ke halaman otorisasi Shopee (auth_partner).
 *   2. Shopee kembali ke callback dengan code + shop_id (atau main_account_id).
 *   3. code ditukar ke access token (± 4 jam) + refresh token (± 30 hari).
 *
 * Satu toko hanya milik satu klien: toko yang sudah terhubung ke tenant
 * lain ditolak (webhook diarahkan ke tenant dari id toko).
 */
class ShopeeConnector
{
    public function __construct(private readonly ShopeeDriver $driver) {}

    public function authorizationUrl(string $state): string
    {
        $redirect = (string) (config('shopee.redirect_url') ?: route('admin.channels.shopee.callback'));
        $redirect .= (str_contains($redirect, '?') ? '&' : '?').http_build_query(['state' => $state]);

        return $this->driver->client()->authorizationUrl($redirect);
    }

    /**
     * @return array{connected: list<ChannelAccount>, rejected: list<string>}
     *                                                                        rejected = id toko yang sudah milik klien lain
     */
    public function connect(#[\SensitiveParameter] string $code, ?string $shopId, ?string $mainAccountId): array
    {
        $tenantId = TenantContext::current()->require();
        $client = $this->driver->client();

        if (! ctype_digit((string) ($shopId ?? $mainAccountId))) {
            throw new ChannelPermanentError('Balasan otorisasi Shopee tidak membawa id toko.');
        }

        $body = ['code' => $code, 'partner_id' => $client->partnerId()];
        $body += $shopId !== null ? ['shop_id' => (int) $shopId] : ['main_account_id' => (int) $mainAccountId];

        $token = $client->publicPost('/api/v2/auth/token/get', $body);
        $credentials = ShopeeDriver::credentialsFrom($token);
        $shopIds = $shopId !== null ? [$shopId] : array_map('strval', array_map('intval', $token['shop_id_list'] ?? []));

        if ($shopIds === []) {
            throw new ChannelPermanentError('Shopee tidak mengembalikan toko apa pun untuk otorisasi ini.');
        }

        $connected = [];
        $rejected = [];
        $context = TenantContext::current();

        foreach ($shopIds as $id) {
            $owner = $context->withoutTenancy(fn () => ChannelAccount::query()
                ->where('channel', 'shopee')
                ->where('environment', $client->environment())
                ->where('external_shop_id', $id)
                ->value('tenant_id'));

            if ($owner !== null && (int) $owner !== $tenantId) {
                $rejected[] = $id;

                continue;
            }

            try {
                $connected[] = $this->save($id, $client, $credentials);
            } catch (UniqueConstraintViolationException) {
                // Klien lain menghubungkan toko yang sama pada saat bersamaan.
                $rejected[] = $id;
            }
        }

        // Nama & region toko; gagal di sini tidak membatalkan koneksi.
        foreach ($connected as $account) {
            try {
                $info = $this->driver->get($account, '/api/v2/shop/get_shop_info');
                $account->fill(array_filter([
                    'name' => filled($info['shop_name'] ?? null) ? mb_substr((string) $info['shop_name'], 0, 255) : null,
                    'region' => filled($info['region'] ?? null) ? mb_substr((string) $info['region'], 0, 8) : null,
                ]))->save();
            } catch (ChannelException $e) {
                $account->forceFill(['last_error' => SecretRedactor::message($e, $account)])->save();
            }
        }

        return ['connected' => $connected, 'rejected' => $rejected];
    }

    private function save(string $id, ShopeeClient $client, CredentialSet $credentials): ChannelAccount
    {
        return DB::transaction(function () use ($id, $client, $credentials) {
            $account = ChannelAccount::query()->firstOrNew([
                'channel' => 'shopee',
                'environment' => $client->environment(),
                'external_shop_id' => $id,
            ]);

            $account->fill(['name' => $account->name ?: 'Toko Shopee '.$id, 'is_active' => true]);
            $account->forceFill(['connected_at' => now(), 'last_error' => null, 'consecutive_failures' => 0, 'throttled_until' => null]);
            $account->save();

            return $account->storeCredentials($credentials);
        });
    }
}
