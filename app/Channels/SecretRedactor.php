<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use Throwable;

/**
 * Menyensor token dan tanda tangan dari pesan galat sebelum disimpan ke
 * basis data atau log. Marketplace kadang memantulkan parameter permintaan
 * (termasuk access_token) di pesan galatnya.
 */
class SecretRedactor
{
    private const MASK = '[disembunyikan]';

    private const PATTERNS = [
        // access_token=..., "refresh_token":"...", sign=..., partner_key: ...
        '/((?:access|refresh)_token|token|sign|signature|secret|partner_key|app_secret|authorization|password)(["\']?\s*[:=]\s*["\']?)([^"\'&\s,}]+)/i',
        '/\b(Bearer)\s+[A-Za-z0-9\-\._~\+\/]+=*/i',
    ];

    public static function message(Throwable|string $error, ?ChannelAccount $account = null, int $limit = 500): string
    {
        $text = $error instanceof Throwable ? $error->getMessage() : $error;

        foreach ($account?->secretValues() ?? [] as $secret) {
            $text = str_replace($secret, self::MASK, $text);
        }

        $text = preg_replace(self::PATTERNS[1], '$1 '.self::MASK, $text) ?? $text;
        $text = preg_replace(self::PATTERNS[0], '$1$2'.self::MASK, $text) ?? $text;

        return mb_substr($text, 0, $limit);
    }
}
