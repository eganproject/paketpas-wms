<?php

namespace App\Channels\TiktokShop;

use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\TiktokShop\Exceptions\TiktokShopRequestRejected;
use App\Channels\TiktokShop\Exceptions\TiktokShopTemporaryError;
use App\Channels\TiktokShop\Exceptions\TiktokShopTokenRejected;
use App\Platform\MarketplaceCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Klien HTTP TikTok Shop Partner API 202309 (diporting dari Optima).
 *
 * Tanda tangan (parameter "sign"): semua query kecuali sign & access_token
 * diurutkan menurut nama, dirangkai {nama}{nilai} di belakang path, lalu
 * body JSON (selain GET); dibungkus app_secret di depan & belakang lalu
 * HMAC-SHA256 dengan kunci app_secret. Access token lewat header
 * x-tts-access-token, cipher toko lewat query shop_cipher.
 *
 * Beda dengan Optima, sengaja:
 *  - Tidak ada pengulangan otomatis (Optima mengulang 3x dengan jeda 2-8
 *    detik, juga paralel 4 sekaligus). Batas laju dan galat sementara
 *    dilempar ke lapisan channel, yang mengistirahatkan toko.
 *  - Rem keras per toko: tiktok_shop.calls_per_minute panggilan per menit.
 *  - Pesan galat tidak pernah memuat URL (URL token membawa app_secret).
 */
class TiktokShopClient
{
    /** "Too many requests". */
    public const RATE_LIMIT_CODES = [36009002, 36009004];

    /** Access token kedaluwarsa / tidak sah: perbarui lalu ulangi. */
    public const TOKEN_CODES = [105001, 105002];

    /** App belum punya izin (paket API) untuk panggilan ini: bukan masalah token. */
    public const MISSING_SCOPE_CODES = [105005];

    /** Cipher toko tidak sah: otorisasi toko tidak berlaku lagi. */
    public const REVOKED_CODES = [36004004];

    public const NOT_CONFIGURED = 'Kunci aplikasi TikTok Shop (App Key & App Secret) belum diisi. Admin platform mengisinya di Admin Platform › Kunci Marketplace.';

    public function credentials(): MarketplaceCredentials
    {
        return app(MarketplaceCredentials::class);
    }

    public function isConfigured(): bool
    {
        return $this->credentials()->isComplete('tiktok_shop');
    }

    private function appSecret(): string
    {
        return $this->credentials()->string('tiktok_shop.app_secret');
    }

    public function appKey(): string
    {
        $this->ensureConfigured();

        return $this->credentials()->string('tiktok_shop.app_key');
    }

    /** @param  array<string, scalar|null>  $query */
    public function sign(string $path, array $query, string $body = ''): string
    {
        $this->ensureConfigured();
        $secret = $this->appSecret();

        unset($query['sign'], $query['access_token']);
        ksort($query);

        $base = $path;

        foreach ($query as $key => $value) {
            $base .= $key.$value;
        }

        return hash_hmac('sha256', $secret.$base.$body.$secret, $secret);
    }

    /** Header Authorization webhook = HMAC-SHA256(app_secret, app_key + isi). */
    public function webhookSignature(string $body): string
    {
        return hash_hmac('sha256', $this->appKey().$body, $this->appSecret());
    }

    /**
     * Halaman otorisasi toko. Dengan service id dipakai tautan Partner
     * Center; tanpa itu tautan lama berbasis app_key.
     */
    public function authorizationUrl(string $state): string
    {
        $this->ensureConfigured();

        if (filled($serviceId = $this->credentials()->string('tiktok_shop.service_id'))) {
            return config('tiktok_shop.hosts.authorize').'?'.http_build_query(['service_id' => $serviceId, 'state' => $state]);
        }

        return rtrim((string) config('tiktok_shop.hosts.auth'), '/').'/oauth/authorize?'.http_build_query(['app_key' => $this->appKey(), 'state' => $state]);
    }

    /**
     * Tukar code (grant authorized_code) atau perbarui token (refresh_token)
     * di host auth. app_secret ikut di query sesuai dokumentasi TikTok.
     *
     * @return array<string, mixed> isi "data"
     */
    public function token(string $grantType, #[\SensitiveParameter] string $value, ?string $shopId = null): array
    {
        $this->ensureConfigured();

        if ($shopId !== null) {
            $this->spend($shopId);
        }

        $refresh = $grantType === 'refresh_token';
        $path = $refresh ? '/api/v2/token/refresh' : '/api/v2/token/get';
        $url = rtrim((string) config('tiktok_shop.hosts.auth'), '/').$path.'?'.http_build_query([
            'app_key' => $this->appKey(),
            'app_secret' => $this->appSecret(),
            'grant_type' => $grantType,
            ($refresh ? 'refresh_token' : 'auth_code') => $value,
        ]);

        return $this->unwrap($this->send('GET', $url, $path, null, ''));
    }

    /**
     * Panggil Open API. $path tanpa versi, mis. "/order/orders/search":
     * versi disisipkan setelah segmen pertama (/order/202309/orders/search).
     * $shopId null = panggilan tanpa rem per toko (hanya saat menghubungkan).
     *
     * @param  array<string, scalar|null>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed> isi "data"
     */
    public function request(
        string $method,
        string $path,
        #[\SensitiveParameter] ?string $accessToken,
        ?string $shopCipher = null,
        array $query = [],
        ?array $body = null,
        ?string $shopId = null,
    ): array {
        $this->ensureConfigured();

        if ($shopId !== null) {
            $this->spend($shopId);
        }

        $method = strtoupper($method);
        $json = $method === 'GET' ? '' : (string) json_encode($body ?? (object) [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$url, $path] = $this->signedUrl($path, $query, $shopCipher, $json);

        return $this->unwrap($this->send($method, $url, $path, $accessToken, $json));
    }

    /**
     * Unggah berkas (multipart). Isi berkas tidak ikut tanda tangan, sesuai
     * aturan TikTok untuk multipart/form-data. Belum diuji ke API sungguhan.
     *
     * @param  array<string, string>  $fields
     * @return array<string, mixed> isi "data"
     */
    public function upload(
        string $path,
        #[\SensitiveParameter] string $accessToken,
        string $shopId,
        string $field,
        string $contents,
        string $filename,
        array $fields = [],
    ): array {
        $this->ensureConfigured();
        $this->spend($shopId);
        [$url, $path] = $this->signedUrl($path, [], null);

        $request = Http::acceptJson()
            ->connectTimeout((int) config('tiktok_shop.connect_timeout', 10))
            ->timeout(max(30, (int) config('tiktok_shop.timeout', 20)))
            ->withHeaders(['x-tts-access-token' => $accessToken])
            ->attach($field, $contents, $filename);

        try {
            return $this->unwrap($request->post($url, $fields));
        } catch (ConnectionException) {
            throw new TiktokShopTemporaryError("Koneksi ke TikTok Shop gagal ({$path}).");
        }
    }

    /**
     * Banyak panggilan GET sekaligus, paling banyak $concurrency berjalan
     * bersamaan (dipakai untuk label massal). Setiap panggilan tetap
     * memakai satu jatah toko; begitu jatah habis, panggilan sisanya tidak
     * dikirim dan dijawab ChannelBudgetExhausted. Galat dikembalikan per
     * kunci, tidak dilempar, supaya satu paket yang ditolak tidak
     * menggagalkan yang lain.
     *
     * @param  array<string, array{path: string, query?: array<string, scalar|null>}>  $calls
     * @return array<string, array<string, mixed>|\Throwable> isi "data" atau galatnya
     */
    public function requestMany(
        array $calls,
        #[\SensitiveParameter] ?string $accessToken,
        ?string $shopCipher,
        ?string $shopId,
        int $concurrency,
    ): array {
        $this->ensureConfigured();

        $results = [];
        $prepared = [];
        $exhausted = null;

        foreach ($calls as $key => $call) {
            $key = (string) $key;

            if ($exhausted === null && $shopId !== null) {
                try {
                    $this->spend($shopId);
                } catch (ChannelBudgetExhausted $e) {
                    $exhausted = $e;
                }
            }

            if ($exhausted !== null) {
                $results[$key] = $exhausted;

                continue;
            }

            $prepared[$key] = $this->signedUrl($call['path'], $call['query'] ?? [], $shopCipher);
        }

        if ($prepared === []) {
            return $results;
        }

        $responses = Http::pool(function (Pool $pool) use ($prepared, $accessToken) {
            foreach ($prepared as $key => [$url]) {
                $pool->as($key)
                    ->acceptJson()
                    ->connectTimeout((int) config('tiktok_shop.connect_timeout', 10))
                    ->timeout((int) config('tiktok_shop.timeout', 20))
                    ->withHeaders(array_filter(['x-tts-access-token' => $accessToken]))
                    ->get($url);
            }
        }, max(1, $concurrency));

        foreach ($prepared as $key => [, $path]) {
            $response = $responses[$key] ?? null;

            if (! $response instanceof Response) {
                // Pesan aslinya memuat URL lengkap: dibuang.
                $results[$key] = new TiktokShopTemporaryError("Koneksi ke TikTok Shop gagal ({$path}).");

                continue;
            }

            try {
                $results[$key] = $this->unwrap($response);
            } catch (\Throwable $e) {
                $results[$key] = $e;
            }
        }

        return $results;
    }

    /**
     * URL bertanda tangan dan path berversinya.
     *
     * @param  array<string, scalar|null>  $query
     * @return array{0: string, 1: string}
     */
    private function signedUrl(string $path, array $query, ?string $shopCipher, string $json = ''): array
    {
        $path = $this->versioned($path);

        $query = array_filter([
            ...$query,
            'app_key' => $this->appKey(),
            'timestamp' => now()->getTimestamp(),
            'shop_cipher' => $shopCipher,
        ], fn ($value) => $value !== null && $value !== '');
        $query['sign'] = $this->sign($path, $query, $json);

        return [rtrim((string) config('tiktok_shop.hosts.api'), '/').$path.'?'.http_build_query($query), $path];
    }

    public function versioned(string $path): string
    {
        $segments = explode('/', ltrim($path, '/'), 2);

        if (preg_match('/^\d{6}$/', explode('/', $segments[1] ?? '')[0])) {
            return '/'.ltrim($path, '/');
        }

        return '/'.$segments[0].'/'.config('tiktok_shop.version', '202309').(isset($segments[1]) ? '/'.$segments[1] : '');
    }

    /**
     * Rem keras per toko. Melempar ChannelBudgetExhausted (pekerjaan ditunda
     * sampai menit berikutnya) alih-alih menunggu di sini.
     */
    /**
     * Unduh PDF dokumen kirim dari doc_url TikTok. Hanya https ke host CDN
     * TikTok (config tiktok_shop.label_hosts), tanpa header (token tidak
     * pernah ikut), tanpa mengikuti pengalihan, dan isinya harus PDF.
     */
    public function downloadDocument(string $url): string
    {
        $this->assertDocumentUrl($url);

        try {
            $response = $this->documentRequest()->get($url);
        } catch (ConnectionException) {
            throw new TiktokShopTemporaryError('Unduh label TikTok Shop gagal tersambung.');
        }

        return $this->documentBody($response);
    }

    /**
     * Unduh banyak PDF sekaligus (paralel, paling banyak $concurrency),
     * dengan aturan yang sama seperti downloadDocument. Unduhan dari CDN
     * TikTok tidak memakai jatah panggilan toko.
     *
     * @param  array<string, string>  $urls
     * @return array<string, string|\Throwable> isi PDF atau galatnya
     */
    public function downloadDocuments(array $urls, int $concurrency): array
    {
        $results = [];
        $valid = [];

        foreach ($urls as $key => $url) {
            try {
                $this->assertDocumentUrl($url);
                $valid[(string) $key] = $url;
            } catch (TiktokShopRequestRejected $e) {
                $results[(string) $key] = $e;
            }
        }

        if ($valid === []) {
            return $results;
        }

        $responses = Http::pool(function (Pool $pool) use ($valid) {
            foreach ($valid as $key => $url) {
                $this->documentRequest($pool->as($key))->get($url);
            }
        }, max(1, $concurrency));

        foreach (array_keys($valid) as $key) {
            $response = $responses[$key] ?? null;

            if (! $response instanceof Response) {
                $results[$key] = new TiktokShopTemporaryError('Unduh label TikTok Shop gagal tersambung.');

                continue;
            }

            try {
                $results[$key] = $this->documentBody($response);
            } catch (\Throwable $e) {
                $results[$key] = $e;
            }
        }

        return $results;
    }

    private function assertDocumentUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['port']) || ! $this->allowedDocumentHost($host)) {
            throw new TiktokShopRequestRejected('Alamat label dari TikTok Shop bukan host TikTok yang dikenal; label tidak diunduh.');
        }
    }

    private function documentRequest(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::createPendingRequest())
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout((int) config('tiktok_shop.connect_timeout', 10))
            ->timeout((int) config('tiktok_shop.timeout', 20));
    }

    private function documentBody(Response $response): string
    {
        if ($response->serverError()) {
            throw new TiktokShopTemporaryError("Unduh label TikTok Shop gagal (HTTP {$response->status()}).");
        }

        $body = $response->body();

        if (! $response->successful() || ! str_starts_with($body, '%PDF')) {
            throw new TiktokShopRequestRejected('Label dari TikTok Shop bukan PDF (HTTP '.$response->status().').');
        }

        return $body;
    }

    private function allowedDocumentHost(string $host): bool
    {
        foreach ((array) config('tiktok_shop.label_hosts', []) as $allowed) {
            $allowed = strtolower(trim((string) $allowed, " .\t"));

            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }

    private function spend(string $shopId): void
    {
        $key = 'tiktok_shop:calls:'.$shopId;
        $limit = max(1, (int) config('tiktok_shop.calls_per_minute', 60));

        if (RateLimiter::attempt($key, $limit, fn () => true, 60) === false) {
            throw new ChannelBudgetExhausted(
                'Batas panggilan Paketpas ke TikTok Shop untuk toko ini tercapai, dilanjutkan nanti.',
                max(1, RateLimiter::availableIn($key)),
            );
        }
    }

    private function send(string $method, string $url, string $path, ?string $accessToken, string $json): Response
    {
        $request = Http::acceptJson()
            ->connectTimeout((int) config('tiktok_shop.connect_timeout', 10))
            ->timeout((int) config('tiktok_shop.timeout', 20))
            ->withHeaders(array_filter(['x-tts-access-token' => $accessToken]));

        try {
            return $method === 'GET'
                ? $request->get($url)
                : $request->withBody($json, 'application/json')->send($method, $url);
        } catch (ConnectionException) {
            // Pesan aslinya memuat URL lengkap (bisa dengan app_secret): dibuang.
            throw new TiktokShopTemporaryError("Koneksi ke TikTok Shop gagal ({$path}).");
        }
    }

    /** @return array<string, mixed> */
    private function unwrap(Response $response): array
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if (! array_key_exists('code', $json)) {
            throw $this->httpFailure($response);
        }

        if ((int) $json['code'] !== 0) {
            throw $this->apiFailure($json, $response);
        }

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @param  array<string, mixed>  $json */
    private function apiFailure(array $json, Response $response): \Throwable
    {
        $code = (int) $json['code'];
        $message = 'TikTok Shop: '.mb_substr((string) ($json['message'] ?? 'error'), 0, 200)." ({$code})"
            .(filled($json['request_id'] ?? null) ? ' request_id '.$json['request_id'] : '');

        return match (true) {
            $response->status() === 429 || in_array($code, self::RATE_LIMIT_CODES, true)
                || str_contains(strtolower($message), 'too many request') => new ChannelRateLimited($message, $this->retryAfter($response)),
            in_array($code, self::TOKEN_CODES, true) => new TiktokShopTokenRejected($message, $code),
            in_array($code, self::MISSING_SCOPE_CODES, true) => new TiktokShopRequestRejected($message, $code),
            str_starts_with((string) $code, '105') || in_array($code, self::REVOKED_CODES, true) => new ChannelAuthExpired($message),
            $response->serverError() => new TiktokShopTemporaryError($message, $code),
            default => new TiktokShopRequestRejected($message, $code),
        };
    }

    private function httpFailure(Response $response): \Throwable
    {
        $message = "TikTok Shop membalas HTTP {$response->status()} tanpa isi yang dikenali.";

        return match (true) {
            $response->status() === 429 => new ChannelRateLimited($message, $this->retryAfter($response)),
            $response->status() === 401 || $response->status() === 403 => new ChannelAuthExpired($message),
            $response->serverError() => new TiktokShopTemporaryError($message),
            default => new TiktokShopRequestRejected($message),
        };
    }

    private function retryAfter(Response $response): ?int
    {
        $value = $response->header('Retry-After');

        return is_numeric($value) ? max(1, (int) $value) : null;
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new ChannelPermanentError(self::NOT_CONFIGURED);
        }
    }
}
