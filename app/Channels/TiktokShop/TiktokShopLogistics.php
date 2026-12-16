<?php

namespace App\Channels\TiktokShop;

use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\TiktokShop\Exceptions\TiktokShopRequestRejected;
use App\Channels\TiktokShop\Exceptions\TiktokShopTemporaryError;
use App\Models\ChannelAccount;

/**
 * Pengiriman TikTok Shop per paket (package): pilihan serah terima, atur
 * kirim (pickup / drop off), resi dan label. Diporting dari Optima, tanpa
 * percobaan ulang otomatis. Satu label = satu panggilan dokumen + satu
 * unduhan PDF dari CDN TikTok; untuk banyak label keduanya paralel.
 */
class TiktokShopLogistics
{
    public const METHODS = ['pickup' => 'PICKUP', 'dropoff' => 'DROP_OFF'];

    public const DOCUMENT_TYPE = 'SHIPPING_LABEL';

    public function __construct(private readonly TiktokShopDriver $driver) {}

    /** Nomor paket pertama pesanan (satu panggilan detail pesanan). */
    public function packageId(ChannelAccount $account, string $orderId): ?string
    {
        $detail = $this->driver->details($account, [$orderId])[0] ?? null;

        return $detail === null ? null : TiktokShopOrderMapper::packageId($detail);
    }

    /**
     * Cara serah terima yang bisa dipakai paket dan jadwal pickup yang masih tersedia.
     *
     * @return array{methods: list<string>, pickup_slots: list<array{start_time: int, end_time: int}>}
     */
    public function shippingOptions(ChannelAccount $account, string $packageId): array
    {
        $data = $this->driver->get($account, '/fulfillment/packages/'.rawurlencode($packageId).'/handover_time_slots');

        $slots = [];

        foreach ($data['pickup_slots'] ?? [] as $slot) {
            // Optima: TikTok mengeja "avaliable"; dua ejaan diterima.
            $available = $slot['avaliable'] ?? $slot['available'] ?? true;

            if (is_array($slot) && $available && is_numeric($slot['start_time'] ?? null) && is_numeric($slot['end_time'] ?? null)) {
                $slots[] = ['start_time' => (int) $slot['start_time'], 'end_time' => (int) $slot['end_time']];
            }
        }

        $methods = [];

        if (! empty($data['can_pickup']) || $slots !== []) {
            $methods[] = 'pickup';
        }

        if (! empty($data['can_drop_off'])) {
            $methods[] = 'dropoff';
        }

        return ['methods' => $methods, 'pickup_slots' => $slots];
    }

    /**
     * Atur kirim satu paket. Pickup butuh jadwal dari shippingOptions().
     *
     * @param  array{start_time: int, end_time: int}|null  $pickupSlot
     */
    public function shipPackage(ChannelAccount $account, string $packageId, string $method, ?array $pickupSlot = null): void
    {
        if (! isset(self::METHODS[$method])) {
            throw new \InvalidArgumentException("Cara kirim TikTok Shop tidak dikenal: {$method}");
        }

        if ($method === 'pickup' && ! isset($pickupSlot['start_time'], $pickupSlot['end_time'])) {
            throw new \InvalidArgumentException('Pickup TikTok Shop butuh jadwal (start_time dan end_time).');
        }

        $this->driver->post($account, '/fulfillment/packages/'.rawurlencode($packageId).'/ship', array_filter([
            'handover_method' => self::METHODS[$method],
            'pickup_slot' => $method === 'pickup'
                ? ['start_time' => (int) $pickupSlot['start_time'], 'end_time' => (int) $pickupSlot['end_time']]
                : null,
        ]));
    }

    public function trackingNumber(ChannelAccount $account, string $packageId): ?string
    {
        $tracking = $this->driver->get($account, '/fulfillment/packages/'.rawurlencode($packageId))['tracking_number'] ?? null;

        return filled($tracking) ? mb_substr((string) $tracking, 0, 100) : null;
    }

    /**
     * Label resi (PDF) per paket. Panggilan dokumen ke TikTok dan unduhan
     * PDF dari CDN-nya dijalankan paralel (tiktok_shop.label_concurrency
     * sekaligus), jadi 50 label tidak lagi menunggu 50 × 2 panggilan
     * berurutan. Tetap tanpa percobaan ulang otomatis: paket yang ditolak
     * masuk failed; paket yang tidak kebagian jatah panggilan toko, kena
     * batas laju, atau gagal tersambung dikembalikan sebagai pending.
     *
     * @param  list<string>  $packageIds
     * @return array{pdfs: array<string, string>, ready: list<string>, pending: list<string>, failed: array<string, string>}
     */
    public function labels(ChannelAccount $account, array $packageIds, ?string $size = null): array
    {
        $size ??= (string) config('tiktok_shop.label_size', 'A6');
        $concurrency = max(1, (int) config('tiktok_shop.label_concurrency', 8));
        $result = ['pdfs' => [], 'ready' => [], 'pending' => [], 'failed' => []];
        $packageIds = array_values(array_unique(array_filter(array_map('strval', $packageIds))));

        if ($packageIds === []) {
            return $result;
        }

        $calls = [];

        foreach ($packageIds as $packageId) {
            $calls[$packageId] = [
                'path' => '/fulfillment/packages/'.rawurlencode($packageId).'/shipping_documents',
                'query' => ['document_type' => self::DOCUMENT_TYPE, 'document_size' => $size],
            ];
        }

        $documents = $this->driver->getMany($account, $calls, $concurrency);
        $urls = [];

        foreach ($packageIds as $packageId) {
            $document = $documents[$packageId] ?? null;

            if ($document instanceof \Throwable) {
                $this->sort($result, $packageId, $document);

                continue;
            }

            $url = (string) ($document['doc_url'] ?? '');

            if ($url === '') {
                // Label belum dibuat TikTok (paket belum diatur kirim).
                $result['pending'][] = $packageId;

                continue;
            }

            $urls[$packageId] = $url;
        }

        foreach ($this->driver->client()->downloadDocuments($urls, $concurrency) as $packageId => $pdf) {
            if ($pdf instanceof \Throwable) {
                $this->sort($result, (string) $packageId, $pdf);

                continue;
            }

            $result['pdfs'][(string) $packageId] = $pdf;
        }

        // Urutan paket seperti yang diminta.
        $result['ready'] = array_values(array_filter($packageIds, fn ($id) => isset($result['pdfs'][$id])));
        $result['pending'] = array_values(array_filter($packageIds, fn ($id) => in_array($id, $result['pending'], true)));

        return $result;
    }

    /**
     * Galat satu paket: ditolak = failed, sementara = pending. Token yang
     * tidak berlaku lagi menghentikan semuanya (toko perlu dihubungkan ulang).
     *
     * @param  array{pdfs: array<string, string>, ready: list<string>, pending: list<string>, failed: array<string, string>}  $result
     */
    private function sort(array &$result, string $packageId, \Throwable $error): void
    {
        match (true) {
            $error instanceof TiktokShopRequestRejected => $result['failed'][$packageId] = mb_substr($error->getMessage(), 0, 200),
            $error instanceof ChannelRateLimited, $error instanceof TiktokShopTemporaryError => $result['pending'][] = $packageId,
            default => throw $error,
        };
    }
}
