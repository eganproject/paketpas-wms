<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Support\DateRange;
use App\Channels\ChannelShipping;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ShipmentOrder;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Pesanan yang ditarik langsung dari toko Shopee/TikTok yang terhubung.
 *
 * Tampil sebagai tab di menu Pesanan. Begitu resinya terbit dan SKU-nya
 * terpetakan, pesanan otomatis menjadi pesanan gudang dan bisa dikemas di
 * QC Kemas (docs/FULFILLMENT.md). Atur kirim & label resi lewat API hanya
 * tampil bila CHANNEL_SHIPPING_ENABLED menyala.
 * Nominal uang tidak ditampilkan di sini (laba ada di Laporan Penjualan).
 */
class ChannelOrderController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.view'),
            new Middleware('can:imports.create', only: ['ship', 'shipMany']),
        ];
    }

    public function index(Request $request): View
    {
        $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'status' => ['nullable', 'in:'.implode(',', ChannelOrder::STATUSES)],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $orders = ChannelOrder::query()
            ->with(['account:id,name,channel', 'items:id,channel_order_id,external_sku,name,quantity,product_id', 'items.product:id,sku,name'])
            ->when($request->filled('account'), fn ($q) => $q->where('channel_account_id', $request->integer('account')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->trim()->value();
                $q->where(fn ($q) => $q->where('external_order_id', $term)
                    ->orWhere('tracking_number', $term)
                    ->orWhereHas('items', fn ($items) => $items->where('external_sku', $term)));
            })
            ->tap(fn ($q) => DateRange::constrain($q, 'ordered_at', $request->input('from'), $request->input('to')))
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        // Pesanan gudangnya (bila sudah ada) untuk tahap QC Kemas / kirim.
        $shipments = ShipmentOrder::query()
            ->with(['outbound' => fn ($q) => $q->withSum('items', 'quantity')->withSum('items', 'scanned_quantity')])
            ->whereKey($orders->getCollection()->pluck('shipment_order_id')->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        $shipping = app(ChannelShipping::class);
        $shippingOn = ChannelShipping::enabled() && $request->user()->can('imports.create');

        // Baris dikirim apa adanya yang ditampilkan, tanpa nominal uang dan
        // data pembeli (laba ada di Laporan Penjualan).
        $orders->through(function (ChannelOrder $order) use ($shipments, $shipping, $shippingOn) {
            $shipment = $order->shipment_order_id ? $shipments->get($order->shipment_order_id) : null;

            return [
                'id' => $order->id,
                'external_order_id' => $order->external_order_id,
                'account' => $order->account ? ['id' => $order->account->id, 'name' => $order->account->name, 'channel' => $order->account->channel] : null,
                'status' => $order->status,
                'ordered_at' => $order->ordered_at?->toIso8601String(),
                'ship_by_at' => $order->ship_by_at?->toIso8601String(),
                'tracking_number' => $order->tracking_number,
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'quantity' => $item->quantity,
                    'sku' => $item->product?->sku ?? $item->external_sku,
                    'name' => $item->product?->name ?? $item->name,
                    'mapped' => $item->product_id !== null,
                ])->values()->all(),
                'needs_mapping' => $order->items->contains(fn ($item) => ! $item->product_id),
                'warehouse' => $shipment ? ['tracking_number' => $shipment->tracking_number, 'stage_label' => $shipment->stageLabel()] : null,
                'error' => $order->shipping_error
                    ?: ($order->sync_error && ! str_starts_with($order->sync_error, 'SKU belum dipetakan') ? $order->sync_error : null),
                'can_arrange' => $shippingOn && $shipping->canArrange($order),
                'can_fetch_label' => $shippingOn && $shipping->canFetchLabel($order),
            ];
        });

        return view('admin.channels.orders', [
            'orders' => $orders,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'counts' => ChannelOrder::query()->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')->pluck('total', 'status'),
            'statusLabels' => self::statusLabels(),
            'shippingEnabled' => ChannelShipping::enabled(),
            'shippingOn' => $shippingOn,
            'maxBatch' => (int) config('channels.fulfillment.max_batch', 50),
        ]);
    }

    /** Atur kirim satu pesanan lewat API marketplace (di balik saklar). */
    public function ship(ChannelOrder $channelOrder, ChannelShipping $shipping): RedirectResponse
    {
        abort_unless(ChannelShipping::enabled(), 404);

        $error = $shipping->arrange($channelOrder);

        return $error === null
            ? back()->with('success', "Pesanan {$channelOrder->external_order_id} sudah diatur kirim"
                .($channelOrder->tracking_number ? " · resi {$channelOrder->tracking_number}." : '. Resinya menyusul saat sinkron berikutnya.'))
            : back()->with('error', $error);
    }

    /** Atur kirim beberapa pesanan sekaligus. */
    public function shipMany(Request $request, ChannelShipping $shipping): RedirectResponse
    {
        abort_unless(ChannelShipping::enabled(), 404);

        $max = (int) config('channels.fulfillment.max_batch', 50);
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:'.$max],
            'ids.*' => ['integer', TenantRule::exists('channel_orders')],
        ])['ids'];

        $done = 0;
        $errors = [];

        foreach (ChannelOrder::query()->with('account')->whereKey($ids)->get() as $order) {
            $error = $shipping->arrange($order);
            $error === null ? $done++ : $errors[] = $error;
        }

        $message = "{$done} pesanan diatur kirim.";

        return $errors === []
            ? back()->with('success', $message)
            : back()->with('error', $message.' Gagal: '.implode(' ', array_slice(array_unique($errors), 0, 3)));
    }

    /**
     * Label resi banyak pesanan untuk dicetak sekaligus. Dijawab JSON: PDF
     * (base64) dalam urutan pesanan yang dipilih; peramban menggabungkannya
     * menjadi satu PDF siap cetak.
     */
    public function labels(Request $request, ChannelShipping $shipping): JsonResponse
    {
        abort_unless(ChannelShipping::enabled(), 404);

        $max = (int) config('channels.fulfillment.max_batch', 50);
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:'.$max],
            'ids.*' => ['integer', TenantRule::exists('channel_orders')],
        ])['ids'];

        // Urutan cetak = urutan yang dipilih di layar.
        $orders = ChannelOrder::query()->whereKey($ids)->get()->sortBy(fn (ChannelOrder $o) => array_search($o->id, $ids))->values();
        $result = $shipping->labels($orders);

        $count = count($result['printed']);
        $notes = [];

        if ($result['pending'] !== []) {
            $notes[] = count($result['pending']).' label belum siap di marketplace, coba lagi sebentar lagi';
        }

        if ($result['failed'] !== []) {
            $notes[] = count($result['failed']).' gagal';
        }

        return response()->json([
            'files' => array_map(fn (array $file) => ['orders' => $file['orders'], 'pdf' => base64_encode($file['pdf'])], $result['files']),
            'printed' => $result['printed'],
            'pending' => $result['pending'],
            'failed' => $result['failed'],
            'message' => "{$count} label siap dicetak".($notes === [] ? '.' : ' · '.implode(' · ', $notes).'.'),
        ]);
    }

    /** Label resi PDF dari marketplace, diunduh sekali lalu disimpan. */
    public function label(ChannelOrder $channelOrder, ChannelShipping $shipping): StreamedResponse|RedirectResponse
    {
        $result = $shipping->label($channelOrder);

        if ($result['path'] === null) {
            return back()->with('error', $result['error']);
        }

        return Storage::disk((string) config('channels.fulfillment.label_disk', 'local'))
            ->response($result['path'], "label-{$channelOrder->external_order_id}.pdf", ['Content-Type' => 'application/pdf'], 'inline');
    }

    /**
     * Nama status untuk ditampilkan.
     *
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            ChannelOrder::STATUS_UNPAID => 'Belum dibayar',
            ChannelOrder::STATUS_TO_SHIP => 'Perlu dikirim',
            ChannelOrder::STATUS_SHIPPED => 'Dikirim',
            ChannelOrder::STATUS_DELIVERED => 'Sampai',
            ChannelOrder::STATUS_COMPLETED => 'Selesai',
            ChannelOrder::STATUS_CANCELLED => 'Dibatalkan',
            ChannelOrder::STATUS_RETURNED => 'Diretur',
            ChannelOrder::STATUS_UNKNOWN => 'Status lain',
        ];
    }
}
