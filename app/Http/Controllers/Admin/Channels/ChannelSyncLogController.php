<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Support\DateRange;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use App\Models\ChannelWebhookEvent;
use App\Support\ChannelLabels;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Riwayat sinkron per toko dan push marketplace yang gagal diproses.
 * Pesan galat di kedua tabel sudah disensor saat dicatat (tanpa token).
 */
class ChannelSyncLogController extends Controller implements HasMiddleware
{
    public const STATUSES = ['running', 'success', 'partial', 'failed', 'throttled', 'skipped'];

    public static function middleware(): array
    {
        return [new Middleware('can:channels.view')];
    }

    public function index(Request $request): View
    {
        $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'status' => ['nullable', 'in:problem,'.implode(',', self::STATUSES)],
            'operation' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $account = $request->filled('account') ? $request->integer('account') : null;
        $status = $request->input('status');

        $runs = ChannelSyncRun::query()
            ->with('account:id,name,channel')
            ->when($account, fn ($q) => $q->where('channel_account_id', $account))
            ->when($status === 'problem', fn ($q) => $q->whereIn('status', ['failed', 'throttled', 'partial']))
            ->when($status && $status !== 'problem', fn ($q) => $q->where('status', $status))
            ->when($request->filled('operation'), fn ($q) => $q->where('operation', $request->input('operation')))
            ->tap(fn ($q) => DateRange::constrain($q, 'created_at', $request->input('from'), $request->input('to')))
            ->latest('id')
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        $failedWebhooks = ChannelWebhookEvent::query()
            ->with('account:id,name,channel')
            ->when($account, fn ($q) => $q->where('channel_account_id', $account))
            ->where('status', 'failed')
            ->latest('id')
            ->limit(20)
            ->get(['id', 'channel_account_id', 'event_type', 'external_order_id', 'status', 'attempts', 'error', 'created_at']);

        $next = ['labels' => ['operations' => ChannelLabels::OPERATIONS, 'statuses' => ChannelLabels::STATUSES]];

        return view('admin.channels.logs', $next + [
            'runs' => $runs,
            'failedWebhooks' => $failedWebhooks,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel', 'last_error', 'status']),
            'operations' => ChannelSyncRun::query()->distinct()->orderBy('operation')->pluck('operation'),
        ]);
    }
}
