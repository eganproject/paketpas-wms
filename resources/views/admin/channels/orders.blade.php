@php
    use App\Http\Controllers\Admin\Channels\ChannelOrderController;
    $labels = ChannelOrderController::statusLabels();
@endphp
<x-app-layout title="Pesanan dari Toko">
    <x-ui.page-header title="Pesanan dari Toko" icon="store"
                      subtitle="Pesanan yang ditarik langsung dari toko Shopee dan TikTok Shop yang terhubung." />

    @php($shippingOn = \App\Channels\ChannelShipping::enabled() && auth()->user()->can('imports.create'))

    <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-4 text-xs leading-5 text-ink-600">
        Pesanan di sini langsung menahan stok untuk semua toko. Begitu resinya terbit dan semua SKU-nya terpetakan,
        pesanan otomatis masuk <span class="font-medium text-ink-800">Pesanan</span> dan bisa discan di QC Kemas.
        @unless (\App\Channels\ChannelShipping::enabled())
            Atur kirim masih dilakukan di Seller Center; resinya ikut tertarik saat sinkron berikutnya.
        @endunless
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

    <form method="POST" action="{{ route('admin.channels.orders.ship-many') }}" id="ship-form">
        @csrf
    </form>

    @if ($shippingOn && $orders->contains(fn ($order) => $shipping->canArrange($order)))
        <div class="mb-3 flex items-center justify-end gap-2">
            <x-ui.button type="submit" form="ship-form" variant="secondary" icon="truck"
                         data-confirm="Atur kirim pesanan yang dicentang?"
                         data-confirm-text="Marketplace langsung mengatur kurir dan menerbitkan resi. Langkah ini tidak bisa dibatalkan dari Paketpas."
                         data-confirm-button="Ya, atur kirim">
                Atur kirim yang dicentang
            </x-ui.button>
        </div>
    @endif

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($orders->isEmpty())
            <x-ui.empty-state icon="store" title="Belum ada pesanan dari toko"
                              description="Pesanan muncul setelah toko dihubungkan dan saklar tarik pesanan dinyalakan di Toko Marketplace." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            @if ($shippingOn)
                                <th class="w-8"><span class="sr-only">Pilih</span></th>
                            @endif
                            <th>Pesanan</th>
                            <th>Barang</th>
                            <th>Status</th>
                            <th>Resi</th>
                            <th>Batas kirim</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            @php($shipment = $order->shipment_order_id ? $shipments->get($order->shipment_order_id) : null)
                            <tr class="align-top" data-channel-order="{{ $order->id }}">
                                @if ($shippingOn)
                                    <td>
                                        @if ($shipping->canArrange($order))
                                            <input type="checkbox" name="ids[]" value="{{ $order->id }}" form="ship-form"
                                                   class="rounded border-ink-300" aria-label="Pilih {{ $order->external_order_id }}">
                                        @endif
                                    </td>
                                @endif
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
                                    @if ($shipment)
                                        <a href="{{ route('admin.orders.index', ['search' => $shipment->tracking_number]) }}"
                                           class="text-xs text-green-700 hover:underline">Gudang: {{ $shipment->stageLabel() }}</a>
                                    @elseif ($order->status === \App\Models\ChannelOrder::STATUS_UNPAID)
                                        <p class="text-xs text-ink-500">Menunggu dibayar</p>
                                    @elseif ($order->status === \App\Models\ChannelOrder::STATUS_TO_SHIP)
                                        @if ($order->items->contains(fn ($item) => ! $item->product_id))
                                            <a href="{{ route('admin.channels.listings.index', ['status' => 'unmapped']) }}" class="text-xs text-amber-700 hover:underline">Petakan SKU dulu</a>
                                        @elseif (blank($order->tracking_number))
                                            <p class="text-xs text-amber-700">Menunggu resi (atur kirim)</p>
                                        @endif
                                    @endif
                                    @if ($order->shipping_error)
                                        <p class="text-xs text-red-700">{{ $order->shipping_error }}</p>
                                    @elseif ($order->sync_error && ! str_starts_with($order->sync_error, 'SKU belum dipetakan'))
                                        <p class="text-xs text-red-700">{{ $order->sync_error }}</p>
                                    @endif
                                    @if ($shippingOn)
                                        <div class="mt-1 flex gap-2">
                                            @if ($shipping->canArrange($order))
                                                <button type="submit" form="ship-form" formaction="{{ route('admin.channels.orders.ship', $order) }}"
                                                        class="text-xs font-medium text-ink-800 hover:underline"
                                                        data-confirm="Atur kirim {{ $order->external_order_id }}?"
                                                        data-confirm-text="Marketplace langsung mengatur kurir dan menerbitkan resi."
                                                        data-confirm-button="Ya, atur kirim">Atur kirim</button>
                                            @endif
                                            @if ($shipping->canFetchLabel($order))
                                                <a href="{{ route('admin.channels.orders.label', $order) }}" target="_blank" class="text-xs font-medium text-ink-800 hover:underline">Label</a>
                                            @endif
                                        </div>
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
