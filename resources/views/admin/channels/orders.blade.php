@php
    use App\Http\Controllers\Admin\Channels\ChannelOrderController;
    $labels = ChannelOrderController::statusLabels();
@endphp
<x-app-layout title="Pesanan dari Toko">
    <x-ui.page-header title="Pesanan dari Toko" icon="store"
                      subtitle="Pesanan yang ditarik langsung dari toko Shopee dan TikTok Shop yang terhubung." />

    <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-4 text-xs leading-5 text-ink-600">
        Pesanan di sini sudah menahan stok untuk toko. Packing dan QC Kemas masih memakai data resi dari Import Resi,
        jadi pesanan bertanda <span class="font-medium text-ink-800">Belum ada di data resi</span> belum bisa discan sampai berkas resinya diunggah.
    </div>

    <form method="GET" action="{{ route('admin.channels.orders.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 sm:flex-row sm:items-center">
        <div class="relative flex-1">
            <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                <x-icon name="search" class="h-4 w-4" />
            </span>
            <x-text-input type="search" name="search" :value="request('search')"
                          placeholder="No. pesanan, resi, atau SKU..." class="pl-8" />
        </div>
        <x-ui.select name="account" class="sm:w-52">
            <option value="">Semua toko</option>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}" @selected((int) request('account') === $account->id)>{{ $account->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="status" class="sm:w-52">
            <option value="">Semua status</option>
            @foreach ($labels as $key => $label)
                <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }} ({{ $counts[$key] ?? 0 }})</option>
            @endforeach
        </x-ui.select>
        <x-ui.button type="submit" variant="secondary" icon="filter">Terapkan</x-ui.button>
    </form>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($orders->isEmpty())
            <x-ui.empty-state icon="store" title="Belum ada pesanan dari toko"
                              description="Pesanan muncul setelah toko dihubungkan dan saklar tarik pesanan dinyalakan di Toko Marketplace." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Pesanan</th>
                            <th>Barang</th>
                            <th>Status</th>
                            <th>Resi</th>
                            <th>Batas kirim</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            <tr class="align-top" data-channel-order="{{ $order->id }}">
                                <td>
                                    <p class="font-mono text-sm text-ink-950">{{ $order->external_order_id }}</p>
                                    <p class="text-xs text-ink-500">{{ $order->account?->name }} · {{ $order->ordered_at?->format('d M Y H:i') ?? '—' }}</p>
                                </td>
                                <td class="text-sm">
                                    @foreach ($order->items as $item)
                                        <p @class(['text-amber-700' => ! $item->product_id])>
                                            {{ $item->quantity }}× <span class="font-mono">{{ $item->product?->sku ?? $item->external_sku ?? '—' }}</span>
                                            <span class="text-ink-500">{{ $item->product?->name ?? $item->name }}</span>
                                            @unless ($item->product_id)
                                                <span class="text-xs">· SKU belum dipetakan</span>
                                            @endunless
                                        </p>
                                    @endforeach
                                </td>
                                <td>
                                    <x-ui.badge :variant="match ($order->status) {
                                        'to_ship' => 'warning',
                                        'cancelled', 'returned' => 'danger',
                                        'shipped', 'delivered', 'completed' => 'success',
                                        default => 'neutral',
                                    }">{{ $labels[$order->status] ?? $order->status }}</x-ui.badge>
                                </td>
                                <td>
                                    <p class="font-mono text-sm">{{ $order->tracking_number ?? '—' }}</p>
                                    @if ($order->tracking_number && $inWarehouse->has($order->tracking_number))
                                        <a href="{{ route('admin.orders.index', ['search' => $order->tracking_number]) }}"
                                           class="text-xs text-green-700 hover:underline">Ada di data resi</a>
                                    @elseif (in_array($order->status, \App\Models\ChannelOrder::RESERVING_STATUSES, true))
                                        <p class="text-xs text-amber-700">Belum ada di data resi</p>
                                    @endif
                                </td>
                                <td class="text-sm">{{ $order->ship_by_at?->format('d M Y H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-ui.pagination :paginator="$orders" />
        @endif
    </div>
</x-app-layout>
