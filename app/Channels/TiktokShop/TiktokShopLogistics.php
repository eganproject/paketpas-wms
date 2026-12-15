<?php

namespace App\Channels\TiktokShop;

use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\TiktokShop\Exceptions\TiktokShopRequestRejected;
use App\Models\ChannelAccount;

/**
 * Pengiriman TikTok Shop per paket (package): pilihan serah terima, atur
 * kirim (pickup / drop off), resi dan label. Diporting dari Optima, tanpa
 * percobaan ulang otomatis dan tanpa unduh paralel: satu label = satu
 * panggilan dokumen + satu unduhan PDF dari CDN TikTok.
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
     * Label resi (PDF) per paket. Paket yang ditolak TikTok masuk failed;
     * bila jatah panggilan toko habis di tengah jalan, sisanya dikembalikan
     * sebagai pending untuk dicoba lagi nanti.
     *
     * @param  list<string>  $packageIds
     * @return array{pdfs: array<string, string>, ready: list<string>, pending: list<string>, failed: array<string, string>}
     */
    public function labels(ChannelAccount $account, array $packageIds, ?string $size = null): array
    {
        $size ??= (string) config('tiktok_shop.label_size', 'A6');
        $result = ['pdfs' => [], 'ready' => [], 'pending' => [], 'failed' => []];
        $packageIds = array_values(array_unique(array_filter(array_map('strval', $packageIds))));

        foreach ($packageIds as $index => $packageId) {
            try {
                $document = $this->driver->get($account, '/fulfillment/packages/'.rawurlencode($packageId).'/shipping_documents', [
                    'document_type' => self::DOCUMENT_TYPE,
                    'document_size' => $size,
                ]);

                $url = (string) ($document['doc_url'] ?? '');

                if ($url === '') {
                    // Label belum dibuat TikTok (paket belum diatur kirim).
                    $result['pending'][] = $packageId;

                    continue;
                }

                $result['pdfs'][$packageId] = $this->driver->client()->downloadDocument($url);
                $result['ready'][] = $packageId;
            } catch (TiktokShopRequestRejected $e) {
                $result['failed'][$packageId] = mb_substr($e->getMessage(), 0, 200);
            } catch (ChannelBudgetExhausted) {
                $result['pending'] = [...$result['pending'], ...array_slice($packageIds, $index)];

                break;
            }
        }

        return $result;
    }
}
