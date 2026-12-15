<x-app-layout title="Retur dari Toko">
    <x-ui.page-header title="Retur dari Toko" icon="return"
                      subtitle="Retur yang diajukan pembeli di marketplace. Begitu barang dikirim balik, dokumen retur gudang disiapkan sebagai draf.">
        @if (auth()->user()->can('channels.map') && auth()->user()->can('returns.create'))
            <x-slot:actions>
                <form method="POST" action="{{ route('admin.channels.returns.retry') }}">
                    @csrf
                    <x-ui.button type="submit" variant="secondary" icon="refresh">Siapkan dokumen yang tertunda</x-ui.button>
                </form>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-4 text-xs leading-5 text-ink-600">
        Dokumen yang disiapkan tetap mengikuti alur gudang: scan resi paket retur di Stasiun Retur Marketplace,
        periksa kondisi barang, lalu ajukan dan setujui. Stok baru bertambah setelah disetujui.
    </div>

    <form method="GET" action="{{ route('admin.channels.returns.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 sm:flex-row sm:items-center">
        <div class="relative flex-1">
            <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                <x-icon name="search" class="h-4 w-4" />
            </span>
            <x-text-input type="search" name="search" :value="request('search')"
                          placeholder="No. retur, no. pesanan, atau resi retur..." class="pl-8" />
        </div>
        <x-ui.select name="account" class="sm:w-52">
            <option value="">Semua toko</option>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}" @selected((int) request('account') === $account->id)>{{ $account->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="link" class="sm:w-52">
            <option value="">Semua status</option>
            @foreach (\App\Models\ChannelReturn::linkLabels() as $key => $label)
                <option value="{{ $key }}" @selected(request('link') === $key)>{{ $label }} ({{ $counts[$key] ?? 0 }})</option>
            @endforeach
        </x-ui.select>
        <x-ui.button type="submit" variant="secondary" icon="filter">Terapkan</x-ui.button>
    </form>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($returns->isEmpty())
            <x-ui.empty-state icon="return" title="Belum ada retur dari toko"
                              description="Retur muncul setelah sinkron retur berjalan untuk toko yang sinkron pesanannya aktif." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Retur</th>
                            <th>Alasan</th>
                            <th class="text-right">Barang</th>
                            <th>Resi retur</th>
                            <th>Dokumen gudang</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($returns as $return)
                            <tr class="align-top" data-return="{{ $return->id }}">
                                <td>
                                    <p class="font-mono text-sm text-ink-950">{{ $return->external_return_id }}</p>
                                    <p class="text-xs text-ink-500">Pesanan <span class="font-mono">{{ $return->external_order_id ?? '—' }}</span>
                                        · {{ $return->account?->name }}</p>
                                    <p class="text-xs text-ink-400">{{ $return->status }} · {{ $return->external_created_at?->format('d M Y H:i') }}</p>
                                </td>
                                <td class="text-sm">{{ \App\Models\ChannelReturn::reasonLabels()[$return->reason] ?? $return->reason }}</td>
                                <td class="text-right text-sm tabular-nums">{{ collect($return->items)->sum('quantity') }}</td>
                                <td class="font-mono text-sm">{{ $return->tracking_number ?? '—' }}</td>
                                <td>
                                    @php
                                        $variant = match ($return->link_status) {
                                            'linked' => 'success',
                                            'needs_mapping' => 'warning',
                                            'dismissed' => 'danger',
                                            default => 'neutral',
                                        };
                                    @endphp
                                    <x-ui.badge :variant="$variant">{{ \App\Models\ChannelReturn::linkLabels()[$return->link_status] ?? '—' }}</x-ui.badge>
                                    @if ($return->returnReceipt)
                                        @can('returns.view')
                                            <a href="{{ route('admin.returns.show', $return->returnReceipt) }}" class="ml-1 font-mono text-sm text-ink-950 hover:underline">{{ $return->returnReceipt->code }}</a>
                                        @else
                                            <span class="ml-1 font-mono text-sm">{{ $return->returnReceipt->code }}</span>
                                        @endcan
                                    @endif
                                    @if ($return->link_note)
                                        <p class="mt-1 text-xs text-ink-500">{{ $return->link_note }}</p>
                                    @endif
                                    @if ($return->link_status === 'needs_mapping')
                                        <a href="{{ route('admin.channels.listings.index', ['account' => $return->channel_account_id, 'status' => 'unmapped']) }}"
                                           class="mt-1 inline-block text-xs text-ink-950 underline">Buka pemetaan SKU</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-ui.pagination :paginator="$returns" />
        @endif
    </div>
</x-app-layout>
