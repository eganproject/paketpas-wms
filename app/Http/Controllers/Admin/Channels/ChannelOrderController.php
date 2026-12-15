<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\ChannelShipping;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ShipmentOrder;
use App\Support\Listing;
use App\Tenancy\TenantRule;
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

        return view('admin.channels.orders', [
            'orders' => $orders,
            'shipments' => $shipments,
            'shipping' => app(ChannelShipping::class),
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'counts' => ChannelOrder::query()->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')->pluck('total', 'status'),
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
        ];
    }
}
