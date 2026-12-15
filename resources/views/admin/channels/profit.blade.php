@php
    $rp = fn ($v) => $v === null ? '-' : 'Rp '.number_format((float) $v, 0, ',', '.');
@endphp
<x-app-layout title="Laba per Pesanan">
    <x-ui.page-header title="Laba per Pesanan Marketplace" icon="chart"
                      subtitle="Harga jual dikurangi potongan marketplace, ongkir yang ditanggung penjual, biaya lain dan HPP barang (paket dihitung dari isinya)." />

    <form method="GET" action="{{ route('admin.channels.profit.index') }}" class="mb-5 flex flex-wrap items-end gap-3" data-profit-filter>
        <label class="text-xs text-ink-600">Dari
            <x-text-input name="from" type="date" class="mt-1 block" :value="$from->toDateString()" />
        </label>
        <label class="text-xs text-ink-600">Sampai
            <x-text-input name="to" type="date" class="mt-1 block" :value="$to->toDateString()" />
        </label>
        <label class="text-xs text-ink-600">Toko
            <x-ui.select name="account" class="mt-1 w-48">
                <option value="">Semua toko</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account->id }}" @selected((int) $accountId === $account->id)>{{ $account->name }}</option>
                @endforeach
            </x-ui.select>
        </label>
        <x-ui.button type="submit" variant="secondary" size="sm" icon="search">Tampilkan</x-ui.button>
    </form>

    <div class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" data-profit-summary>
        <x-ui.stat-card label="Pesanan" :value="number_format($total['orders'], 0, ',', '.')" icon="box" />
        <x-ui.stat-card label="Penjualan" :value="$rp($total['revenue'])" icon="chart" data-profit-revenue />
        <x-ui.stat-card label="Potongan + ongkir" :value="$rp($total['fee'] + $total['shipping'])" icon="layers" />
        @if ($canViewCost)
            <x-ui.stat-card label="Laba" :value="$rp($total['profit'])" icon="chart" accent data-profit-total
                            :hint="$total['missing_cost'] ? $total['missing_cost'].' pesanan tanpa HPP tidak dihitung' : 'HPP '.$rp($total['cost'])" />
        @endif
    </div>

    @if ($total['estimated'])
        <p class="mb-4 text-xs text-amber-700">{{ $total['estimated'] }} pesanan belum punya data keuangan dari marketplace; potongannya perkiraan dari persen di Ringkasan Bisnis.</p>
    @endif

    @if ($byAccount->isNotEmpty())
        <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-5" data-profit-by-account>
            <h2 class="text-sm font-semibold text-ink-950">Ringkasan per toko</h2>
            <div class="mt-3 overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Toko</th>
                            <th class="text-right">Pesanan</th>
                            <th class="text-right">Penjualan</th>
                            <th class="text-right">Potongan</th>
                            <th class="text-right">Ongkir</th>
                            <th class="text-right">Biaya lain</th>
                            @if ($canViewCost)
                                <th class="text-right">HPP</th>
                                <th class="text-right">Laba</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($byAccount as $sum)
                            <tr>
                                <td class="text-sm font-medium text-ink-950">{{ $sum['name'] }}</td>
                                <td class="text-right">{{ $sum['orders'] }}</td>
                                <td class="text-right">{{ $rp($sum['revenue']) }}</td>
                                <td class="text-right">{{ $rp($sum['fee']) }}</td>
                                <td class="text-right">{{ $rp($sum['shipping']) }}</td>
                                <td class="text-right">{{ $rp($sum['other']) }}</td>
                                @if ($canViewCost)
                                    <td class="text-right">{{ $rp($sum['cost']) }}</td>
                                    <td class="text-right font-semibold">{{ $rp($sum['profit']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="rounded-2xl border border-ink-100 bg-white p-5" data-profit-orders>
        @if ($orders->isEmpty())
            <x-ui.empty-state title="Belum ada pesanan" description="Tidak ada pesanan marketplace pada periode ini." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Pesanan</th>
                            <th>Toko</th>
                            <th class="text-right">Penjualan</th>
                            <th class="text-right">Potongan</th>
                            <th class="text-right">Ongkir</th>
                            <th class="text-right">Biaya lain</th>
                            @if ($canViewCost)
                                <th class="text-right">HPP</th>
                                <th class="text-right">Laba</th>
                            @endif
                            <th>Sumber</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            @php($row = $rows[$order->id])
                            <tr data-profit-order="{{ $order->id }}">
                                <td>
                                    <a href="{{ route('admin.channels.profit.show', $order) }}" class="text-sm font-medium text-ink-950 hover:underline">{{ $order->external_order_id }}</a>
                                    <div class="text-xs text-ink-500">{{ $order->ordered_at?->format('d/m/Y H:i') }}</div>
                                </td>
                                <td class="text-sm">{{ $order->account?->name }}</td>
                                <td class="text-right">{{ $rp($row['revenue']) }}</td>
                                <td class="text-right">{{ $rp($row['fee']) }}@if ($row['fee_estimated'])<span class="text-amber-700">*</span>@endif</td>
                                <td class="text-right">{{ $rp($row['shipping']) }}</td>
                                <td class="text-right">{{ $rp($row['other']) }}</td>
                                @if ($canViewCost)
                                    <td class="text-right">{{ $row['missing_cost'] ? 'HPP kosong' : $rp($row['cost']) }}</td>
                                    <td class="text-right font-semibold">{{ $rp($row['profit']) }}</td>
                                @endif
                                <td><x-ui.badge :variant="$row['source'] === 'estimate' ? 'warning' : 'neutral'">{{ $sourceLabels[$row['source']] }}</x-ui.badge></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-ink-500">* potongan perkiraan</p>
            <x-ui.pagination :paginator="$orders" />
        @endif
    </div>
</x-app-layout>
