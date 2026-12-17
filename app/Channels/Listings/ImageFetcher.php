<?php

namespace App\Channels\Listings;

use App\Channels\Exceptions\ChannelException;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Models\Product;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Mengambil isi gambar produk untuk diunggah ulang ke toko tujuan.
 *
 *  - "local:{path}"  gambar barang Paketpas di disk public.
 *  - https://...     gambar dari CDN marketplace sumber. Hanya https, tanpa
 *                    alamat IP/localhost, tanpa mengikuti pengalihan, maks
 *                    MAX_BYTES, dan isinya harus gambar.
 */
class ImageFetcher
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public static function local(string $path): string
    {
        return 'local:'.$path;
    }

    /** @return array{0: string, 1: string} isi, nama berkas */
    public function fetch(string $ref): array
    {
        if (str_starts_with($ref, 'local:')) {
            $path = substr($ref, 6);
            $disk = Storage::disk(Product::IMAGE_DISK);

            if (str_contains($path, '..') || ! $disk->exists($path)) {
                throw new ChannelPermanentError('Gambar barang tidak ditemukan: '.basename($path));
            }

            return [(string) $disk->get($path), basename($path)];
        }

        $parts = parse_url($ref);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || $host === 'localhost'
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || ! str_contains($host, '.')) {
            throw new ChannelPermanentError('Alamat gambar sumber tidak diizinkan.');
        }

        try {
            $response = Http::withOptions(['allow_redirects' => false])
                ->connectTimeout(10)
                ->timeout(30)
                ->get($ref);
        } catch (ConnectionException) {
            throw new ChannelException('Gambar sumber tidak bisa diunduh ('.$host.').');
        }

        $type = strtolower((string) $response->header('Content-Type'));
        $body = $response->body();

        if (! $response->successful() || ! str_starts_with($type, 'image/') || strlen($body) === 0 || strlen($body) > self::MAX_BYTES) {
            throw new ChannelPermanentError('Gambar sumber tidak bisa dipakai ('.$host.', HTTP '.$response->status().').');
        }

        $extension = match (true) {
            str_contains($type, 'png') => 'png',
            str_contains($type, 'webp') => 'webp',
            default => 'jpg',
        };

        return [$body, substr(sha1($ref), 0, 16).'.'.$extension];
    }
}
