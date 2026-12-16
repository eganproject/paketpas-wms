<?php

namespace App\Channels\Shopee;

use App\Channels\Shopee\Exceptions\ShopeeRequestRejected;
use App\Models\ChannelAccount;
use Illuminate\Support\Sleep;

/**
 * Pengiriman Shopee: atur kirim (pickup / dropoff / kurir non-integrasi)
 * dan label resi, diporting dari Optima dengan panggilan yang jauh lebih
 * sedikit:
 *
 *  - label dibuat per kelompok (maks 50 pesanan per panggilan), bukan per
 *    pesanan;
 *  - status dokumen dicek beberapa kali saja (config shopee.document_poll_*),
 *    lalu pesanan yang belum siap dikembalikan sebagai "pending" untuk
 *    dicoba lagi nanti, bukan diulang terus;
 *  - tidak ada prefetch label di latar belakang.
 */
class ShopeeLogistics
{
    public const BATCH = 50;

    public const METHODS = ['pickup', 'dropoff', 'non_integrated'];

    public function __construct(private readonly ShopeeDriver $driver) {}

    /**
     * Pilihan cara kirim untuk satu pesanan.
     *
     * @return array{methods: list<string>, pickup_addresses: list<array{address_id: int, address: string, time_slots: list<array{pickup_time_id: string, date: ?int, text: ?string}>}>, dropoff_branches: list<array{branch_id: int, name: string}>}
     */
    public function shippingOptions(ChannelAccount $account, string $orderSn, ?string $packageNumber = null): array
    {
        $response = $this->driver->withPackage($packageNumber, fn (array $package) => $this->driver->get(
            $account, '/api/v2/logistics/get_shipping_parameter', ['order_sn' => $orderSn, ...$package],
        ))['response'] ?? [];

        $methods = array_values(array_filter(
            self::METHODS,
            fn (string $method) => array_key_exists($method, (array) ($response['info_needed'] ?? [])),
        ));

        $addresses = [];

        foreach ($response['pickup']['address_list'] ?? [] as $address) {
            $addresses[] = [
                'address_id' => (int) ($address['address_id'] ?? 0),
                'address' => mb_substr(trim(implode(', ', array_filter([
                    $address['address'] ?? null, $address['city'] ?? null, $address['state'] ?? null,
                ]))), 0, 255),
                'time_slots' => array_map(fn ($slot) => [
                    'pickup_time_id' => (string) ($slot['pickup_time_id'] ?? ''),
                    'date' => isset($slot['date']) ? (int) $slot['date'] : null,
                    'text' => $slot['time_text'] ?? null,
                ], array_values((array) ($address['time_slot_list'] ?? []))),
            ];
        }

        $branches = [];

        foreach ($response['dropoff']['branch_list'] ?? [] as $branch) {
            $branches[] = ['branch_id' => (int) ($branch['branch_id'] ?? 0), 'name' => mb_substr((string) ($branch['address'] ?? ''), 0, 255)];
        }

        return ['methods' => $methods, 'pickup_addresses' => $addresses, 'dropoff_branches' => $branches];
    }

    /**
     * Atur kirim. $details berisi isian cara kirim, misalnya
     * ['address_id' => 1, 'pickup_time_id' => 'x'] untuk pickup, atau
     * ['tracking_number' => 'RESI'] untuk kurir non-integrasi.
     *
     * @param  array<string, mixed>  $details
     */
    public function shipOrder(ChannelAccount $account, string $orderSn, string $method, array $details = [], ?string $packageNumber = null): void
    {
        if (! in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException("Cara kirim Shopee tidak dikenal: {$method}");
        }

        $this->driver->withPackage($packageNumber, fn (array $package) => $this->driver->post(
            $account, '/api/v2/logistics/ship_order', ['order_sn' => $orderSn, ...$package, $method => $details === [] ? new \stdClass : $details],
        ));
    }

    /**
     * Label resi untuk banyak pesanan sekaligus.
     *
     * @param  list<array{order_sn: string, package_number?: ?string}>  $orders
     * files = PDF per kelompok beserta pesanan di dalamnya (urutan halaman
     * mengikuti urutan pesanan yang diminta).
     *
     * @return array{pdfs: list<string>, files: list<array{orders: list<string>, pdf: string}>, ready: list<string>, pending: list<string>, failed: array<string, string>}
     */
    public function labels(ChannelAccount $account, array $orders, ?string $documentType = null): array
    {
        $type = $documentType ?? (string) config('shopee.label_type', 'THERMAL_AIR_WAYBILL');
        $result = ['pdfs' => [], 'files' => [], 'ready' => [], 'pending' => [], 'failed' => []];

        foreach (array_chunk($this->orderList($orders), self::BATCH) as $chunk) {
            $part = $this->labelChunk($account, $chunk, $type);
            $result['ready'] = [...$result['ready'], ...$part['ready']];
            $result['pending'] = [...$result['pending'], ...$part['pending']];
            $result['failed'] += $part['failed'];

            if ($part['pdf'] !== null) {
                // Satu PDF per kelompok 50 pesanan; biasanya hanya satu.
                $result['pdfs'][] = $part['pdf'];
                $result['files'][] = ['orders' => $part['ready'], 'pdf' => $part['pdf']];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string}>  $list
     * @return array{pdf: ?string, ready: list<string>, pending: list<string>, failed: array<string, string>}
     */
    private function labelChunk(ChannelAccount $account, array $list, string $type): array
    {
        $failed = [];

        $created = $this->driver->post($account, '/api/v2/logistics/create_shipping_document', [
            'order_list' => array_map(fn ($o) => [...$o, 'shipping_document_type' => $type], $list),
        ])['response']['result_list'] ?? [];

        foreach ($created as $row) {
            if (filled($row['fail_error'] ?? null)) {
                $failed[(string) $row['order_sn']] = $this->failMessage($row);
            }
        }

        $waiting = array_values(array_filter($list, fn ($o) => ! isset($failed[$o['order_sn']])));
        $ready = [];
        $attempts = max(1, (int) config('shopee.document_poll_attempts', 5));

        for ($i = 0; $i < $attempts && $waiting !== []; $i++) {
            if ($i > 0) {
                Sleep::for(max(0, (int) config('shopee.document_poll_ms', 1500)))->milliseconds();
            }

            $rows = $this->driver->post($account, '/api/v2/logistics/get_shipping_document_result', [
                'order_list' => array_map(fn ($o) => [...$o, 'shipping_document_type' => $type], $waiting),
            ])['response']['result_list'] ?? [];

            $still = [];
            $byOrder = collect($rows)->keyBy(fn ($row) => (string) ($row['order_sn'] ?? ''));

            foreach ($waiting as $order) {
                $row = $byOrder->get($order['order_sn']);
                $status = strtoupper((string) ($row['status'] ?? ''));

                match (true) {
                    $status === 'READY' => $ready[] = $order,
                    $status === 'FAILED' || filled($row['fail_error'] ?? null) => $failed[$order['order_sn']] = $this->failMessage((array) $row),
                    default => $still[] = $order,
                };
            }

            $waiting = $still;
        }

        $pdf = null;

        if ($ready !== []) {
            try {
                $pdf = $this->driver->download($account, '/api/v2/logistics/download_shipping_document', [
                    'shipping_document_type' => $type,
                    'order_list' => $ready,
                ]);
            } catch (ShopeeRequestRejected $e) {
                foreach ($ready as $order) {
                    $failed[$order['order_sn']] = $e->getMessage();
                }

                $ready = [];
            }
        }

        return [
            'pdf' => $pdf,
            'ready' => array_column($ready, 'order_sn'),
            'pending' => array_column($waiting, 'order_sn'),
            'failed' => $failed,
        ];
    }

    /**
     * @param  list<array{order_sn: string, package_number?: ?string}>  $orders
     * @return list<array{order_sn: string, package_number?: string}>
     */
    private function orderList(array $orders): array
    {
        $list = [];

        foreach ($orders as $order) {
            $sn = (string) ($order['order_sn'] ?? '');

            if ($sn === '' || isset($list[$sn])) {
                continue;
            }

            $list[$sn] = ['order_sn' => $sn, ...(filled($order['package_number'] ?? null) ? ['package_number' => (string) $order['package_number']] : [])];
        }

        return array_values($list);
    }

    /** @param  array<string, mixed>  $row */
    private function failMessage(array $row): string
    {
        return mb_substr((string) (($row['fail_message'] ?? '') ?: ($row['fail_error'] ?? 'gagal')), 0, 200);
    }
}
