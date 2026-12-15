<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ShipmentOrder;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Pesanan yang ditarik langsung dari toko Shopee/TikTok yang terhubung.
 *
 * Tampil sebagai tab di menu Pesanan supaya semua pesanan terlihat di satu
 * tempat. Packing dan QC Kemas masih memakai data Import Resi, jadi setiap
 * pesanan diberi tanda apakah resinya sudah ada di data resi gudang.
 * Nominal uang tidak ditampilkan di sini (laba ada di Laporan Penjualan).
 */
class ChannelOrderController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.view'),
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

        // Resi yang sudah ada di data Import Resi: pesanan itu sudah bisa
        // dipacking lewat QC Kemas.
        $tracking = $orders->getCollection()->pluck('tracking_number')->filter()->unique()->values();
        $inWarehouse = $tracking->isEmpty()
            ? collect()
            : ShipmentOrder::query()->whereIn('tracking_number', $tracking)->pluck('id', 'tracking_number');

        return view('admin.channels.orders', [
            'orders' => $orders,
            'inWarehouse' => $inWarehouse,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'counts' => ChannelOrder::query()->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')->pluck('total', 'status'),
        ]);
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
