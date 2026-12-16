<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\ChannelOrderFulfillment;
use App\Channels\ChannelReturnLinker;
use App\Channels\ListingSynchronizer;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\Product;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pemetaan produk/varian marketplace ke SKU internal.
 *
 * Pasangan otomatis dibuat dari kode SKU yang sama persis; pasangan manual
 * menimpanya dan tidak pernah diubah oleh tarikan katalog berikutnya.
 * Hanya listing yang terpasang yang ikut dikirim stoknya.
 */
class ChannelListingController extends Controller implements HasMiddleware
{
    public const FILTERS = ['unmapped', 'mapped', 'auto', 'manual', 'removed'];

    public function __construct(
        private readonly ListingSynchronizer $listings,
        private readonly ChannelReturnLinker $returns,
        private readonly ChannelOrderFulfillment $fulfillment,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:channels.view', only: ['index']),
            new Middleware('can:channels.map', only: ['update', 'reset', 'autoMatch']),
        ];
    }

    public function index(Request $request): View
    {
        $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'status' => ['nullable', 'in:'.implode(',', self::FILTERS)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $status = $request->input('status');

        $listings = ChannelListing::query()
            ->with(['account:id,name,channel', 'product:id,sku,name'])
            ->when($request->filled('account'), fn ($q) => $q->where('channel_account_id', $request->integer('account')))
            ->when($status === 'removed', fn ($q) => $q->whereNotNull('removed_at'), fn ($q) => $q->whereNull('removed_at'))
            ->when($status === 'unmapped', fn ($q) => $q->whereNull('product_id'))
            ->when($status === 'mapped', fn ($q) => $q->whereNotNull('product_id'))
            ->when(in_array($status, ['auto', 'manual'], true), fn ($q) => $q->where('match_type', $status))
            ->when($request->filled('search'), function (Builder $q) use ($request) {
                $term = $request->string('search')->trim()->value();
                $q->where(fn (Builder $q) => $q
                    ->whereLike('title', "%{$term}%")
                    ->orWhereLike('variant_name', "%{$term}%")
                    ->orWhereLike('external_sku', "%{$term}%")
                    ->orWhere('external_product_id', $term)
                    ->orWhereHas('product', fn ($p) => $p->whereLike('sku', "%{$term}%")));
            })
            // Yang belum terpasang lebih dulu: itu yang perlu dikerjakan.
            ->orderByRaw('CASE WHEN product_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('title')
            ->orderBy('id')
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        $base = ChannelListing::query()->whereNull('removed_at')
            ->when($request->filled('account'), fn ($q) => $q->where('channel_account_id', $request->integer('account')));

        return view('admin.channels.listings', [
            'listings' => $listings,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'stats' => [
                'total' => (clone $base)->count(),
                'unmapped' => (clone $base)->whereNull('product_id')->count(),
                'manual' => (clone $base)->where('match_type', ChannelListing::MATCH_MANUAL)->count(),
            ],
        ]);
    }

    /** Pasangkan manual ke SKU internal yang diketik. */
    public function update(Request $request, ChannelListing $listing): RedirectResponse
    {
        $sku = trim((string) $request->validate([
            'sku' => ['required', 'string', 'max:100'],
        ], [], ['sku' => 'SKU internal'])['sku']);

        $product = Product::query()->where('sku', $sku)->first()
            ?? Product::query()->whereRaw('LOWER(sku) = ?', [mb_strtolower($sku)])->first();

        if (! $product) {
            throw ValidationException::withMessages(['sku' => "SKU {$sku} tidak ada di master barang."]);
        }

        $this->listings->mapManually($listing, $product);
        $this->returns->retryPending($listing->account);
        $this->fulfillment->retryWaiting($listing->channel_account_id);

        return back()->with('success', "Listing \"{$listing->title}\" dipasangkan manual ke {$product->sku}.");
    }

    /** Lepas pasangan manual; listing kembali dicocokkan lewat kode SKU. */
    public function reset(ChannelListing $listing): RedirectResponse
    {
        $this->listings->resetToAuto($listing);
        $this->returns->retryPending($listing->account);
        $this->fulfillment->retryWaiting($listing->channel_account_id);

        $message = $listing->product_id
            ? "Listing \"{$listing->title}\" kembali dicocokkan otomatis."
            : "Listing \"{$listing->title}\" dilepas; tidak ada SKU internal yang sama.";

        return back()->with('success', $message);
    }

    /** Cocokkan ulang semua listing non-manual (mis. setelah barang baru didaftarkan). */
    public function autoMatch(Request $request): RedirectResponse
    {
        $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
        ]);

        $account = $request->filled('account') ? ChannelAccount::query()->findOrFail($request->integer('account')) : null;
        $changed = $this->listings->autoMatch($account);
        $linked = $this->returns->retryPending($account);
        $this->fulfillment->retryWaiting($account?->id);

        $message = "Cocokkan otomatis selesai: {$changed} listing berubah pasangan.";

        if ($linked > 0) {
            $message .= " {$linked} retur kini punya dokumen retur gudang.";
        }

        return back()->with('success', $message);
    }
}
