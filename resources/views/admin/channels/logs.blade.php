<x-app-layout title="Riwayat Sinkron Marketplace">
    <x-ui.page-header title="Riwayat Sinkron" icon="history"
                      subtitle="Setiap tarikan pesanan, kiriman stok, tarikan katalog, dan retur per toko, beserta galatnya." />

    @php $broken = $accounts->filter(fn ($a) => filled($a->last_error)); @endphp
    @if ($broken->isNotEmpty())
        <div class="mb-5 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" data-account-errors>
            <p class="font-semibold">Galat terakhir per toko</p>
            <ul class="mt-2 space-y-1 text-xs">
                @foreach ($broken as $account)
                    <li><span class="font-semibold">{{ $account->name }}:</span> {{ $account->last_error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="GET" action="{{ route('admin.channels.logs.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 sm:flex-row sm:items-center">
        <x-ui.select name="account" class="sm:w-52">
            <option value="">Semua toko</option>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}" @selected((int) request('account') === $account->id)>{{ $account->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="operation" class="sm:w-48">
            <option value="">Semua pekerjaan</option>
            @foreach ($operations as $operation)
                <option value="{{ $operation }}" @selected(request('operation') === $operation)>{{ \App\Support\ChannelLabels::operation($operation) }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="status" class="sm:w-44">
            <option value="">Semua status</option>
            <option value="problem" @selected(request('status') === 'problem')>Bermasalah</option>
            @foreach (\App\Http\Controllers\Admin\Channels\ChannelSyncLogController::STATUSES as $status)
                <option value="{{ $status }}" @selected(request('status') === $status)>{{ \App\Support\ChannelLabels::status($status) }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.button type="submit" variant="secondary" icon="filter">Terapkan</x-ui.button>
    </form>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($runs->isEmpty())
            <x-ui.empty-state icon="history" title="Belum ada riwayat sinkron" />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Toko</th>
                            <th>Pekerjaan</th>
                            <th>Status</th>
                            <th class="text-right">Item</th>
                            <th>Keterangan / galat</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($runs as $run)
                            <tr class="align-top" data-run="{{ $run->id }}">
                                <td class="whitespace-nowrap text-sm">{{ $run->started_at?->format('d M H:i:s') }}</td>
                                <td class="text-sm">{{ $run->account?->name }}</td>
                                <td class="text-sm">{{ \App\Support\ChannelLabels::operation($run->operation) }} <span class="text-xs text-ink-400">{{ \App\Support\ChannelLabels::trigger($run->trigger) }}</span></td>
                                <td>
                                    <x-ui.badge :variant="match ($run->status) { 'success' => 'success', 'failed' => 'danger', 'throttled', 'partial' => 'warning', default => 'neutral' }">{{ \App\Support\ChannelLabels::status($run->status) }}</x-ui.badge>
                                </td>
                                <td class="text-right text-sm tabular-nums">{{ $run->items_count }}</td>
                                <td class="max-w-md text-xs">
                                    @if ($run->summary)<p class="text-ink-600">{{ $run->summary }}</p>@endif
                                    @if ($run->error)<p class="text-rose-700">{{ $run->error }}</p>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-ui.pagination :paginator="$runs" />
        @endif
    </div>

    @if ($failedWebhooks->isNotEmpty())
        <div class="mt-5 overflow-hidden rounded-2xl border border-ink-100 bg-white" data-failed-webhooks>
            <div class="border-b border-ink-100 px-5 py-3">
                <h2 class="text-sm font-semibold text-ink-950">Push marketplace yang gagal diproses</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr><th>Waktu</th><th>Toko</th><th>Jenis</th><th>Pesanan</th><th class="text-right">Percobaan</th><th>Galat</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($failedWebhooks as $event)
                            <tr class="align-top">
                                <td class="whitespace-nowrap text-sm">{{ $event->created_at?->format('d M H:i') }}</td>
                                <td class="text-sm">{{ $event->account?->name }}</td>
                                <td class="text-sm">{{ $event->event_type }}</td>
                                <td class="font-mono text-sm">{{ $event->external_order_id ?? '—' }}</td>
                                <td class="text-right text-sm">{{ $event->attempts }}</td>
                                <td class="max-w-md text-xs text-rose-700">{{ $event->error }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-app-layout>
