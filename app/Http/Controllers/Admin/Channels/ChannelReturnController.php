<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Support\DateRange;
use App\Channels\ChannelReturnLinker;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelReturn;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Retur dari toko marketplace dan dokumen retur gudang yang disiapkan
 * untuknya. Data pembeli tidak disimpan maupun ditampilkan.
 */
class ChannelReturnController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:channels.view', only: ['index']),
            new Middleware('can:channels.map', only: ['retry']),
            new Middleware('can:returns.create', only: ['retry']),
        ];
    }

    public function index(Request $request): View
    {
        $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'link' => ['nullable', 'in:'.implode(',', array_keys(ChannelReturn::linkLabels()))],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $returns = ChannelReturn::query()
            ->with(['account:id,name,channel', 'returnReceipt:id,code,status'])
            ->when($request->filled('account'), fn ($q) => $q->where('channel_account_id', $request->integer('account')))
            ->when($request->filled('link'), fn ($q) => $q->where('link_status', $request->input('link')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->trim()->value();
                $q->where(fn ($q) => $q->where('external_return_id', $term)
                    ->orWhere('external_order_id', $term)
                    ->orWhere('tracking_number', $term));
            })
            ->tap(fn ($q) => DateRange::constrain($q, 'external_created_at', $request->input('from'), $request->input('to')))
            ->orderByDesc('external_created_at')
            ->orderByDesc('id')
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        $next = ['linkLabels' => ChannelReturn::linkLabels()];

        return view('admin.channels.returns', $next + [
            'returns' => $returns,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'counts' => ChannelReturn::query()->selectRaw('link_status, COUNT(*) as total')
                ->groupBy('link_status')->pluck('total', 'link_status'),
        ]);
    }

    /** Coba siapkan lagi dokumen untuk retur yang menunggu (tanpa memanggil marketplace). */
    public function retry(ChannelReturnLinker $linker): RedirectResponse
    {
        $linked = $linker->retryPending();

        return back()->with('success', $linked > 0
            ? "{$linked} retur kini punya dokumen retur gudang."
            : 'Belum ada retur yang bisa dibuatkan dokumen: periksa pemetaan SKU atau tunggu resi retur.');
    }
}
