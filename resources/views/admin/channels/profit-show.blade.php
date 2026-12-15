@php
    $rp = fn ($v) => $v === null ? '-' : 'Rp '.number_format((float) $v, 0, ',', '.');
@endphp
<x-app-layout title="Laba Pesanan {{ $order->external_order_id }}">
    <x-ui.page-header :title="'Laba Pesanan '.$order->external_order_id" icon="chart"
                      :subtitle="($order->account?->name ?? '-').' · '.($order->ordered_at?->format('d/m/Y H:i') ?? '-')" />

    <div class="mb-4">
        <a href="{{ route('admin.channels.profit.index') }}" class="text-xs text-ink-600 hover:underline">← Kembali ke daftar</a>
    </div>

    <div class="mb-5 grid gap-4 xl:grid-cols-3">
        <div class="rounded-2xl border border-ink-100 bg-white p-5 xl:col-span-2" data-profit-breakdown>
            <h2 class="text-sm font-semibold text-ink-950">Rincian</h2>
            <dl class="mt-3 grid grid-cols-2 gap-y-2 text-sm">
                <dt class="text-ink-500">Penjualan</dt><dd class="text-right">{{ $rp($row['revenue']) }}</dd>
                <dt class="text-ink-500">Potongan marketplace @if ($row['fee_estimated'])(perkiraan)@endif</dt><dd class="text-right">− {{ $rp($row['fee']) }}</dd>
                <dt class="text-ink-500">Ongkir ditanggung penjual</dt><dd class="text-right">− {{ $rp($row['shipping']) }}</dd>
                <dt class="text-ink-500">Biaya lain</dt><dd class="text-right">− {{ $rp($row['other']) }}</dd>
                @if ($canViewCost)
                    <dt class="text-ink-500">HPP</dt><dd class="text-right" data-profit-cost>− {{ $row['missing_cost'] ? 'HPP kosong' : $rp($row['cost']) }}</dd>
                    <dt class="font-semibold text-ink-950">Laba</dt><dd class="text-right font-semibold" data-profit-value>{{ $rp($row['profit']) }}</dd>
                @endif
                @if ($row['settlement'] !== null)
                    <dt class="text-ink-500">Dana diterima dari marketplace</dt><dd class="text-right">{{ $rp($row['settlement']) }}</dd>
                @endif
            </dl>
            <p class="mt-3 text-xs text-ink-500">Sumber: {{ $sourceLabels[$row['source']] }}
                @if ($order->finance_synced_at) · data marketplace diambil {{ $order->finance_synced_at->format('d/m/Y H:i') }}@endif
                @if ($order->finance_error) · gagal ambil: {{ $order->finance_error }}@endif
            </p>
        </div>

        <div class="rounded-2xl border border-ink-100 bg-white p-5" data-profit-manual>
            <h2 class="text-sm font-semibold text-ink-950">Isian manual</h2>
            <p class="mt-1 text-xs text-ink-500">Isi bila data marketplace belum ada atau salah. Isian manual mengalahkan data marketplace; kosongkan untuk kembali ke data marketplace.</p>
            @if ($canUpdate)
                <form method="POST" action="{{ route('admin.channels.profit.update', $order) }}" class="mt-3 space-y-3">
                    @csrf
                    @method('PUT')
                    <label class="block text-xs text-ink-600">Potongan marketplace
                        <x-text-input name="manual_fee_amount" type="number" step="0.01" min="0" class="mt-1 block w-full" :value="old('manual_fee_amount', $order->manual_fee_amount)" />
                    </label>
                    <label class="block text-xs text-ink-600">Ongkir ditanggung penjual
                        <x-text-input name="manual_shipping_cost" type="number" step="0.01" min="0" class="mt-1 block w-full" :value="old('manual_shipping_cost', $order->manual_shipping_cost)" />
                    </label>
                    <label class="block text-xs text-ink-600">Biaya lain
                        <x-text-input name="manual_other_cost" type="number" step="0.01" class="mt-1 block w-full" :value="old('manual_other_cost', $order->manual_other_cost)" />
                    </label>
                    <label class="block text-xs text-ink-600">Catatan
                        <x-text-input name="manual_note" type="text" maxlength="255" class="mt-1 block w-full" :value="old('manual_note', $order->manual_note)" />
                    </label>
                    @foreach (['manual_fee_amount', 'manual_shipping_cost', 'manual_other_cost', 'manual_note'] as $field)
                        <x-input-error :messages="$errors->get($field)" />
                    @endforeach
                    <x-ui.button type="submit" size="sm" icon="check">Simpan</x-ui.button>
                </form>
            @else
                <dl class="mt-3 grid grid-cols-2 gap-y-1 text-sm">
                    <dt class="text-ink-500">Potongan</dt><dd class="text-right">{{ $rp($order->manual_fee_amount) }}</dd>
                    <dt class="text-ink-500">Ongkir</dt><dd class="text-right">{{ $rp($order->manual_shipping_cost) }}</dd>
                    <dt class="text-ink-500">Biaya lain</dt><dd class="text-right">{{ $rp($order->manual_other_cost) }}</dd>
                </dl>
            @endif
            @if ($order->manual_updated_at)
                <p class="mt-2 text-xs text-ink-500">Terakhir diubah {{ $order->manual_updated_at->format('d/m/Y H:i') }}</p>
            @endif
        </div>
    </div>

    <div class="rounded-2xl border border-ink-100 bg-white p-5" data-profit-items>
        <h2 class="text-sm font-semibold text-ink-950">Barang</h2>
        <div class="mt-3 overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="text-right">Jumlah</th>
                        <th class="text-right">Harga</th>
                        <th class="text-right">Diskon</th>
                        @if ($canViewCost)
                            <th class="text-right">HPP satuan</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        <tr>
                            <td>
                                <div class="text-sm font-medium text-ink-950">{{ $item->product?->sku ?? $item->external_sku }}</div>
                                <div class="text-xs text-ink-500">{{ $item->name }}</div>
                            </td>
                            <td class="text-right">{{ $item->quantity }}</td>
                            <td class="text-right">{{ $rp($item->unit_price) }}</td>
                            <td class="text-right">{{ $rp($item->discount_amount) }}</td>
                            @if ($canViewCost)
                                <td class="text-right">{{ $item->unit_cost === null ? 'Kosong' : $rp($item->unit_cost) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-app-layout>
