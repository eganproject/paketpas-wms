<?php

namespace App\Channels;

use App\Channels\Contracts\SupportsBulkLabels;
use App\Channels\Contracts\SupportsShipping;
use App\Channels\Data\LabelBatch;
use App\Channels\Exceptions\ChannelException;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Atur kirim dan label resi lewat API marketplace, untuk pesanan toko yang
 * dikemas di gudang. Endpointnya belum diuji di sandbox, jadi semuanya di
 * balik saklar CHANNEL_SHIPPING_ENABLED (bawaan mati) dan saklar utama
 * CHANNEL_SYNC_ENABLED. Selama mati, atur kirim tetap di Seller Center dan
 * resinya ikut tertarik saat sinkron pesanan berikutnya.
 *
 * Hanya dijalankan atas klik orang (bukan otomatis untuk setiap pesanan),
 * supaya jumlah panggilan tetap kecil. Lihat docs/FULFILLMENT.md.
 */
class ChannelShipping
{
    public function __construct(
        private readonly ChannelRegistry $registry,
        private readonly ChannelThrottle $throttle,
        private readonly ChannelOrderFulfillment $fulfillment,
        private readonly ChannelStockNotifier $notifier,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('channels.sync_enabled') && (bool) config('channels.fulfillment.shipping_enabled');
    }

    /** Pesanan yang boleh diatur kirimnya sekarang. */
    public function canArrange(ChannelOrder $order): bool
    {
        return self::enabled()
            && $order->status === ChannelOrder::STATUS_TO_SHIP
            && blank($order->tracking_number)
            && $this->driverFor($order) !== null;
    }

    public function canFetchLabel(ChannelOrder $order): bool
    {
        return self::enabled()
            && filled($order->tracking_number)
            && in_array($order->status, [ChannelOrder::STATUS_TO_SHIP, ChannelOrder::STATUS_SHIPPED], true)
            && $this->driverFor($order) !== null;
    }

    /**
     * Atur kirim satu pesanan. Bila resinya langsung terbit, pesanan itu
     * langsung menjadi pesanan gudang (siap discan di QC Kemas).
     *
     * @return string|null pesan galat untuk ditampilkan, null bila berhasil
     */
    public function arrange(ChannelOrder $order): ?string
    {
        $order->loadMissing('account');

        if (! $this->canArrange($order)) {
            return "Pesanan {$order->external_order_id} tidak bisa diatur kirimnya dari sini.";
        }

        $account = $order->account;

        if (! $account->isUsable()) {
            return "Toko {$account->name} belum tersambung.";
        }

        if (! $this->throttle->acquire($account, 'orders')) {
            return "Batas panggilan toko {$account->name} tercapai. Coba lagi sebentar.";
        }

        $method = (string) $account->setting('ship_method', config('channels.fulfillment.default_ship_method', 'dropoff'));

        try {
            $tracking = $this->driverFor($order)->arrangeShipment($account, $order->external_order_id, $method);
        } catch (ChannelException $e) {
            $message = SecretRedactor::message($e, $account, 255);
            $order->forceFill(['shipping_error' => $message])->save();

            return $message;
        }

        $touched = DB::transaction(function () use ($order, $tracking) {
            $locked = ChannelOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'shipping_arranged_at' => now(),
                'shipping_error' => null,
                'tracking_number' => $tracking ?? $locked->tracking_number,
            ])->save();

            return $this->fulfillment->sync($locked);
        });

        $this->notifier->productsChanged($touched);
        $order->refresh();

        return null;
    }

    /**
     * Path label di disk label (diunduh sekali, lalu dipakai ulang).
     *
     * @return array{path: ?string, error: ?string}
     */
    public function label(ChannelOrder $order): array
    {
        $order->loadMissing('account');
        $disk = Storage::disk((string) config('channels.fulfillment.label_disk', 'local'));

        if ($order->label_path && $disk->exists($order->label_path)) {
            return ['path' => $order->label_path, 'error' => null];
        }

        if (! $this->canFetchLabel($order)) {
            return ['path' => null, 'error' => 'Label belum bisa diambil untuk pesanan ini.'];
        }

        if (! $this->throttle->acquire($order->account, 'orders')) {
            return ['path' => null, 'error' => 'Batas panggilan toko tercapai. Coba lagi sebentar.'];
        }

        try {
            $pdf = $this->driverFor($order)->shippingLabel($order->account, $order->external_order_id);
        } catch (ChannelException $e) {
            return ['path' => null, 'error' => SecretRedactor::message($e, $order->account, 255)];
        }

        if ($pdf === null || $pdf === '') {
            return ['path' => null, 'error' => 'Label belum siap di marketplace. Coba lagi beberapa menit lagi.'];
        }

        $this->store($order, $pdf);

        return ['path' => $order->label_path, 'error' => null];
    }

    /**
     * Label banyak pesanan sekaligus untuk dicetak berurutan.
     *
     * Label yang pernah diunduh langsung dipakai dari disk. Sisanya diambil
     * per toko dengan satu panggilan massal (SupportsBulkLabels): Shopee
     * satu dokumen per 50 pesanan, TikTok Shop paralel. Label satu pesanan
     * disimpan supaya cetak ulang tidak memanggil marketplace lagi.
     *
     * files berisi PDF dalam urutan pesanan yang diminta; satu berkas Shopee
     * bisa memuat beberapa pesanan.
     *
     * @param  Collection<int, ChannelOrder>  $orders
     * @return array{files: list<array{orders: list<int>, pdf: string}>, printed: list<int>, pending: list<string>, failed: array<string, string>}
     */
    public function labels(Collection $orders): array
    {
        $orders = $orders->values();
        $orders->loadMissing('account');
        $disk = Storage::disk((string) config('channels.fulfillment.label_disk', 'local'));

        /** @var array<int, string> $pdfByOrder isi PDF per pesanan (berkas satu pesanan) */
        $pdfByOrder = [];
        /** @var list<array{orders: list<int>, pdf: string}> $shared berkas berisi beberapa pesanan */
        $shared = [];
        $pending = [];
        $failed = [];
        $toFetch = [];

        foreach ($orders as $order) {
            if ($order->label_path && $disk->exists($order->label_path)) {
                $pdfByOrder[$order->id] = (string) $disk->get($order->label_path);
            } elseif (! $this->canFetchLabel($order)) {
                $failed[$order->external_order_id] = 'Label belum bisa diambil untuk pesanan ini (belum ada resi atau status tidak cocok).';
            } else {
                $toFetch[$order->channel_account_id][] = $order;
            }
        }

        foreach ($toFetch as $group) {
            $account = $group[0]->account;
            $external = collect($group)->keyBy('external_order_id');

            if (! $account->isUsable()) {
                $failed += array_fill_keys($external->keys()->all(), "Toko {$account->name} belum tersambung.");

                continue;
            }

            if (! $this->throttle->acquire($account, 'orders')) {
                $pending = [...$pending, ...$external->keys()->all()];

                continue;
            }

            $driver = $this->driverFor($group[0]);

            try {
                if ($driver instanceof SupportsBulkLabels) {
                    $batch = $driver->shippingLabels($account, $external->keys()->all());
                } else {
                    $batch = $this->oneByOne($driver, $account, $external->keys()->all());
                }
            } catch (ChannelException $e) {
                $failed += array_fill_keys($external->keys()->all(), SecretRedactor::message($e, $account, 255));

                continue;
            }

            foreach ($batch->files as $file) {
                $ids = collect($file['orders'])->map(fn ($id) => $external->get($id)?->id)->filter()->values()->all();

                if ($ids === []) {
                    continue;
                }

                if (count($ids) === 1) {
                    $order = $external->first(fn (ChannelOrder $o) => $o->id === $ids[0]);
                    $this->store($order, $file['pdf']);
                    $pdfByOrder[$order->id] = $file['pdf'];
                } else {
                    $shared[] = ['orders' => $ids, 'pdf' => $file['pdf']];
                }
            }

            $pending = [...$pending, ...$batch->pending];
            $failed += $batch->failed;
        }

        // Susun berkas mengikuti urutan pesanan yang diminta.
        $files = [];
        $placed = [];

        foreach ($orders as $order) {
            if (isset($pdfByOrder[$order->id])) {
                $files[] = ['orders' => [$order->id], 'pdf' => $pdfByOrder[$order->id]];

                continue;
            }

            foreach ($shared as $index => $file) {
                if (! isset($placed[$index]) && in_array($order->id, $file['orders'], true)) {
                    $files[] = $file;
                    $placed[$index] = true;
                }
            }
        }

        return [
            'files' => $files,
            'printed' => collect($files)->pluck('orders')->flatten()->map(fn ($id) => (int) $id)->values()->all(),
            'pending' => array_values(array_unique($pending)),
            'failed' => $failed,
        ];
    }

    /**
     * Cadangan untuk driver tanpa label massal: satu per satu.
     *
     * @param  list<string>  $externalOrderIds
     */
    private function oneByOne(SupportsShipping $driver, ChannelAccount $account, array $externalOrderIds): LabelBatch
    {
        $files = [];
        $pending = [];
        $failed = [];

        foreach ($externalOrderIds as $id) {
            try {
                $pdf = $driver->shippingLabel($account, $id);
            } catch (ChannelPermanentError $e) {
                $failed[$id] = SecretRedactor::message($e, $account, 255);

                continue;
            }

            $pdf === null || $pdf === '' ? $pending[] = $id : $files[] = ['orders' => [$id], 'pdf' => $pdf];
        }

        return new LabelBatch($files, $pending, $failed);
    }

    private function store(ChannelOrder $order, string $pdf): void
    {
        $path = "tenants/{$order->tenant_id}/channel-labels/{$order->id}.pdf";
        Storage::disk((string) config('channels.fulfillment.label_disk', 'local'))->put($path, $pdf);
        $order->forceFill(['label_path' => $path, 'label_fetched_at' => now()])->save();
    }

    private function driverFor(ChannelOrder $order): ?SupportsShipping
    {
        $channel = $order->account?->channel;

        if ($channel === null || ! $this->registry->has($channel)) {
            return null;
        }

        $driver = $this->registry->for($channel);

        return $driver instanceof SupportsShipping ? $driver : null;
    }
}
