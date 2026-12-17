<?php

namespace App\Channels\Shopee;

use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\Shopee\Exceptions\ShopeeRequestRejected;
use App\Channels\Shopee\Exceptions\ShopeeTemporaryError;
use App\Channels\Shopee\Exceptions\ShopeeTokenRejected;
use App\Platform\MarketplaceCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Klien HTTP Shopee Open Platform v2 (diporting dari Optima).
 *
 * Tanda tangan HMAC-SHA256 dengan partner key:
 *   API publik & auth : partner_id + path + timestamp
 *   API toko          : partner_id + path + timestamp + access_token + shop_id
 *
 * Beda dengan Optima, sengaja:
 *  - Tidak ada pengulangan otomatis di dalam klien. Batas laju dan galat
 *    sementara dilempar ke lapisan channel, yang mengistirahatkan toko
 *    dengan jeda berlipat. (Optima mengulang setelah 2 lalu 4 detik, juga
 *    untuk POST, dan mengirim 8 permintaan paralel.)
 *  - Rem keras per toko: paling banyak shopee.calls_per_minute panggilan
 *    per menit dari Paketpas, apa pun pekerjaannya.
 *  - Pesan galat tidak pernah memuat URL (URL membawa access_token & sign).
 */
class ShopeeClient
{
    public const RATE_LIMIT_ERRORS = ['error_rate_limit', 'error_too_many_request', 'error_busy', 'error_server_busy'];

    public const TOKEN_ERRORS = ['invalid_acceess_token', 'invalid_access_token', 'error_invalid_access_token'];

    public const AUTH_ERRORS = ['error_auth', 'invalid_refresh_token', 'refresh_token_expired', 'error_param_shop_id_not_found', 'error_shop_not_authorized'];

    public const TEMPORARY_ERRORS = ['error_server', 'error_inner', 'error_network', 'error_system', 'error_timeout'];

    public const NOT_CONFIGURED = 'Kunci aplikasi Shopee (Partner ID & Partner Key) belum diisi. Admin platform mengisinya di Admin Platform › Kunci Marketplace.';

    public function credentials(): MarketplaceCredentials
    {
        return app(MarketplaceCredentials::class);
    }

    public function environment(): string
    {
        $environment = $this->credentials()->string('shopee.environment') ?: 'live';

        return in_array($environment, ['live', 'sandbox'], true) ? $environment : 'live';
    }

    public function isConfigured(): bool
    {
        return $this->credentials()->isComplete('shopee');
    }

    public function host(): string
    {
        return rtrim((string) config('shopee.hosts.'.$this->environment()), '/');
    }

    public function partnerId(): int
    {
        $this->ensureConfigured();

        return (int) $this->credentials()->string('shopee.partner_id');
    }

    public function sign(string $path, int $timestamp, ?string $accessToken = null, ?string $shopId = null): string
    {
        $this->ensureConfigured();

        return hash_hmac(
            'sha256',
            $this->partnerId().$path.$timestamp.($accessToken ?? '').($shopId ?? ''),
            $this->credentials()->string('shopee.partner_key'),
        );
    }

    /** Halaman otorisasi toko di Shopee; pemilik toko login lalu menyetujui. */
    public function authorizationUrl(string $redirectUrl): string
    {
        $path = '/api/v2/shop/auth_partner';
        $timestamp = now()->getTimestamp();

        return $this->host().$path.'?'.http_build_query([
            'partner_id' => $this->partnerId(),
            'timestamp' => $timestamp,
            'sign' => $this->sign($path, $timestamp),
            'redirect' => $redirectUrl,
        ]);
    }

    /**
     * POST API publik/auth (tanpa access token), mis. tukar code & refresh.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function publicPost(string $path, array $body, ?string $shopId = null): array
    {
        if ($shopId !== null) {
            $this->spend($shopId);
        }

        $timestamp = now()->getTimestamp();

        return $this->parse($this->send('POST', $path, [
            'partner_id' => $this->partnerId(),
            'timestamp' => $timestamp,
            'sign' => $this->sign($path, $timestamp),
        ], $body));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function shopGet(string $shopId, #[\SensitiveParameter] string $accessToken, string $path, array $query = []): array
    {
        return $this->parse($this->shopSend('GET', $shopId, $accessToken, $path, $query, []));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function shopPost(string $shopId, #[\SensitiveParameter] string $accessToken, string $path, array $body = []): array
    {
        return $this->parse($this->shopSend('POST', $shopId, $accessToken, $path, [], $body));
    }

    /**
     * Unggah gambar (media_space/upload_image, multipart "image"). API
     * publik Shopee: ditandatangani tanpa token toko, tapi jatah panggilan
     * tetap dihitung per toko. Belum diuji ke API sungguhan.
     *
     * @return array<string, mixed>
     */
    public function uploadImage(string $shopId, string $contents, string $filename): array
    {
        $this->spend($shopId);
        $path = '/api/v2/media_space/upload_image';
        $timestamp = now()->getTimestamp();
        $url = $this->host().$path.'?'.http_build_query([
            'partner_id' => $this->partnerId(),
            'timestamp' => $timestamp,
            'sign' => $this->sign($path, $timestamp),
        ]);

        try {
            $response = Http::acceptJson()
                ->connectTimeout((int) config('shopee.connect_timeout', 10))
                ->timeout(max(30, (int) config('shopee.timeout', 20)))
                ->attach('image', $contents, $filename)
                ->post($url);
        } catch (ConnectionException) {
            throw new ShopeeTemporaryError("Koneksi ke Shopee gagal ({$path}).");
        }

        return $this->parse($response);
    }

    /**
     * POST yang membalas berkas (label resi PDF). Balasan JSON = galat.
     *
     * @param  array<string, mixed>  $body
     */
    public function shopDownload(string $shopId, #[\SensitiveParameter] string $accessToken, string $path, array $body = []): string
    {
        $response = $this->shopSend('POST', $shopId, $accessToken, $path, [], $body);

        if (str_contains((string) $response->header('Content-Type'), 'json')) {
            $this->parse($response);

            throw new ShopeeRequestRejected('Shopee tidak mengirim berkas.');
        }

        if ($response->failed()) {
            throw $this->httpFailure($response);
        }

        return $response->body();
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     */
    private function shopSend(string $method, string $shopId, string $accessToken, string $path, array $query, array $body): Response
    {
        $this->spend($shopId);
        $timestamp = now()->getTimestamp();

        return $this->send($method, $path, [
            'partner_id' => $this->partnerId(),
            'timestamp' => $timestamp,
            'access_token' => $accessToken,
            'shop_id' => (int) $shopId,
            'sign' => $this->sign($path, $timestamp, $accessToken, $shopId),
            ...$query,
        ], $body);
    }

    /**
     * Rem keras per toko. Melempar ChannelBudgetExhausted (pekerjaan ditunda
     * sampai menit berikutnya) alih-alih menunggu di sini.
     */
    private function spend(string $shopId): void
    {
        $key = 'shopee:calls:'.$this->environment().':'.$shopId;
        $limit = max(1, (int) config('shopee.calls_per_minute', 30));

        if (RateLimiter::attempt($key, $limit, fn () => true, 60) === false) {
            throw new ChannelBudgetExhausted(
                'Batas panggilan Paketpas ke Shopee untuk toko ini tercapai, dilanjutkan nanti.',
                max(1, RateLimiter::availableIn($key)),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     */
    private function send(string $method, string $path, array $query, array $body): Response
    {
        $url = $this->host().$path.'?'.http_build_query($query);
        $request = Http::acceptJson()
            ->connectTimeout((int) config('shopee.connect_timeout', 10))
            ->timeout((int) config('shopee.timeout', 20));

        try {
            return $method === 'GET' ? $request->get($url) : $request->asJson()->post($url, $body);
        } catch (ConnectionException) {
            // Pesan aslinya memuat URL lengkap (dengan access_token): dibuang.
            throw new ShopeeTemporaryError("Koneksi ke Shopee gagal ({$path}).");
        }
    }

    /** @return array<string, mixed> */
    private function parse(Response $response): array
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if (filled($json['error'] ?? null)) {
            throw $this->apiFailure($json, $response);
        }

        if ($response->failed()) {
            throw $this->httpFailure($response);
        }

        return $json;
    }

    /** @param  array<string, mixed>  $json */
    private function apiFailure(array $json, Response $response): \Throwable
    {
        $error = (string) $json['error'];
        $message = 'Shopee: '.mb_substr((string) ($json['message'] ?? $error), 0, 200)." ({$error})"
            .(filled($json['request_id'] ?? null) ? ' request_id '.$json['request_id'] : '');

        return match (true) {
            $response->status() === 429 || in_array($error, self::RATE_LIMIT_ERRORS, true)
                || str_contains($error, 'too_many') || str_contains($error, 'rate_limit') => new ChannelRateLimited($message, $this->retryAfter($response)),
            in_array($error, self::TOKEN_ERRORS, true) => new ShopeeTokenRejected($message, $error),
            in_array($error, self::AUTH_ERRORS, true) => new ChannelAuthExpired($message),
            in_array($error, self::TEMPORARY_ERRORS, true) || $response->serverError() => new ShopeeTemporaryError($message, $error),
            default => new ShopeeRequestRejected($message, $error),
        };
    }

    private function httpFailure(Response $response): \Throwable
    {
        $message = "Shopee membalas HTTP {$response->status()}.";

        return match (true) {
            $response->status() === 429 => new ChannelRateLimited($message, $this->retryAfter($response)),
            $response->status() === 401 || $response->status() === 403 => new ChannelAuthExpired($message),
            $response->serverError() => new ShopeeTemporaryError($message),
            default => new ShopeeRequestRejected($message),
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
