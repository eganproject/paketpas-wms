<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelReturn;
use App\Models\ChannelSyncRun;
use App\Platform\MarketplaceCredentials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Toko marketplace milik klien yang sedang login: status koneksi, ringkasan
 * pemetaan SKU, dan saklar sinkron per toko. Hanya toko tenant aktif yang
 * terlihat (scope tenant); toko klien lain 404.
 */
class ChannelAccountController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:channels.view', only: ['index']),
            new Middleware('can:channels.update', only: ['update']),
        ];
    }

    public function index(): View
    {
        $accounts = ChannelAccount::query()
            ->withCount([
                'listings as listings_count' => fn ($q) => $q->whereNull('removed_at'),
                'listings as mapped_count' => fn ($q) => $q->whereNull('removed_at')->whereNotNull('product_id'),
                'returns as pending_returns_count' => fn ($q) => $q->where('link_status', ChannelReturn::LINK_NEEDS_MAPPING),
            ])
            ->orderBy('channel')
            ->orderBy('name')
            ->get();

        $lastRuns = ChannelSyncRun::query()
            ->whereIn('channel_account_id', $accounts->modelKeys())
            ->whereIn('id', ChannelSyncRun::query()->selectRaw('MAX(id)')->groupBy('channel_account_id', 'operation'))
            ->get()
            ->groupBy('channel_account_id');

        return view('admin.channels.index', [
            'accounts' => $accounts,
            'lastRuns' => $lastRuns,
            'syncEnabled' => (bool) config('channels.sync_enabled'),
            'warehouses' => \App\Models\Warehouse::options(),
            'multiWarehouse' => \App\Models\Warehouse::moduleEnabled(),
            // Galat menghubungkan toko (lihat RedirectsConnectErrors), tampil sebagai kotak tetap.
            'connectError' => session('channel_error') ?? session(NextFrontendResponses::CARRIED_FLASH.'.channel_error'),
            'missingCredentials' => [
                'shopee' => app(MarketplaceCredentials::class)->missing('shopee'),
                'tiktok_shop' => app(MarketplaceCredentials::class)->missing('tiktok_shop'),
            ],
        ]);
    }

    /**
     * Saklar per toko. Menyalakan kirim stok butuh konfirmasi eksplisit:
     * dua aplikasi yang sama-sama mengirim stok ke toko yang sama saling
     * menimpa (dan memicu peringatan "abnormal API behavior" Shopee).
     */
    public function update(Request $request, ChannelAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'order_sync_enabled' => ['required', 'boolean'],
            'stock_push_enabled' => ['required', 'boolean'],
            'confirm_single_writer' => ['nullable', 'boolean'],
            // Sumber stok yang dikirim: kosong = jumlah semua gudang.
            'stock_warehouse_id' => ['sometimes', ...\App\Models\Warehouse::rule()],
        ], [], ['stock_warehouse_id' => 'sumber stok']);

        $turningOnStock = $data['stock_push_enabled'] && ! $account->stock_push_enabled;

        if ($turningOnStock && ! $request->boolean('confirm_single_writer')) {
            throw ValidationException::withMessages([
                'confirm_single_writer' => 'Centang konfirmasi bahwa aplikasi lain (mis. Optima) sudah berhenti mengirim stok ke toko ini.',
            ]);
        }

        if ($turningOnStock && (! $data['is_active'] || $account->status !== ChannelAccount::STATUS_CONNECTED)) {
            throw ValidationException::withMessages([
                'stock_push_enabled' => 'Toko harus terhubung dan aktif sebelum kirim stok dinyalakan.',
            ]);
        }

        $account->fill([
            'is_active' => $data['is_active'],
            'order_sync_enabled' => $data['order_sync_enabled'],
            'stock_push_enabled' => $data['stock_push_enabled'],
        ]);

        if (array_key_exists('stock_warehouse_id', $data)) {
            $account->stock_warehouse_id = $data['stock_warehouse_id'] ?: null;
        }

        $sourceChanged = $account->isDirty('stock_warehouse_id');

        if ($turningOnStock) {
            // Kiriman pertama setelah dinyalakan selalu rekonsiliasi penuh.
            $account->forceFill(['last_full_stock_push_at' => null]);
        }

        $account->save();

        // Sumber stok berubah: semua toko dihitung ulang (jatah dibagi per sumber).
        if ($sourceChanged) {
            app(\App\Channels\StockAllocator::class)->repushAll();
        }

        $mapped = ChannelListing::query()->where('channel_account_id', $account->id)->live()->mapped()->count();
        $message = "Pengaturan toko {$account->name} disimpan.";

        if ($turningOnStock) {
            $message .= " Stok {$mapped} listing yang sudah dipetakan akan dikirim pada sinkron berikutnya.";
        }

        return back()->with('success', $message);
    }
}
