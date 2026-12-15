<x-app-layout title="Alokasi Stok">
    <x-ui.page-header title="Alokasi Stok per Toko" icon="layers"
                      subtitle="Bagi stok tersedia ke tiap toko marketplace: persen atau jumlah tetap. Total jatah tidak pernah melebihi stok tersedia." />

    <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-4 text-xs leading-5 text-ink-600">
        Stok tersedia = saldo rak dikurangi dokumen keluar yang belum diproses dan pesanan marketplace terbuka.
        Toko dengan jatah mendapat bagiannya lebih dulu; bila jatahnya melebihi stok, semua dipotong sebanding.
        Paket mengikuti jatah barang isinya di toko itu. Hanya toko yang tersambung dan kirim stoknya menyala yang ikut dibagi.
    </div>

    <div class="mb-5 grid gap-4 xl:grid-cols-3">
        <div class="rounded-2xl border border-ink-100 bg-white p-5 xl:col-span-2" data-allocation-accounts>
            <h2 class="text-sm font-semibold text-ink-950">Jatah bawaan tiap toko (semua SKU)</h2>
            @if ($accounts->isEmpty())
                <p class="mt-2 text-xs text-ink-500">Belum ada toko terhubung.</p>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Toko</th>
                                <th>Ikut dibagi</th>
                                <th>Jatah</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($accounts as $account)
                                <tr data-allocation-account="{{ $account->id }}">
                                    <td class="text-sm font-medium text-ink-950">{{ $account->name }}</td>
                                    <td>
                                        @if ($participants->contains('id', $account->id))
                                            <x-ui.badge variant="success">Ya</x-ui.badge>
                                        @else
                                            <x-ui.badge>Tidak (kirim stok mati)</x-ui.badge>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($canUpdate)
                                            <form method="POST" action="{{ route('admin.channels.allocations.account', $account) }}" class="flex flex-wrap items-center gap-2">
                                                @csrf
                                                @method('PUT')
                                                <x-ui.select name="mode" class="w-40">
                                                    <option value="" @selected($account->stock_allocation_mode === null)>Ikut sisa</option>
                                                    <option value="percent" @selected($account->stock_allocation_mode === 'percent')>Persen</option>
                                                    <option value="fixed" @selected($account->stock_allocation_mode === 'fixed')>Jumlah tetap</option>
                                                </x-ui.select>
                                                <x-text-input name="value" type="number" min="0" step="1" class="w-28" :value="$account->stock_allocation_value" />
                                                <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan</x-ui.button>
                                            </form>
                                        @else
                                            <span class="text-sm">{{ \App\Models\ChannelStockAllocation::describe($account->stock_allocation_mode, $account->stock_allocation_value) }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-input-error :messages="$errors->get('value')" class="mt-2" />
            @endif
        </div>

        <div class="rounded-2xl border border-ink-100 bg-white p-5" data-allocation-remainder>
            <h2 class="text-sm font-semibold text-ink-950">Sisa yang tidak dijatahkan</h2>
            <p class="mt-1 text-xs text-ink-500">Untuk toko yang memakai "Ikut sisa".</p>
            @if ($canUpdate)
                <form method="POST" action="{{ route('admin.channels.allocations.remainder') }}" class="mt-3 space-y-2">
                    @csrf
                    @method('PUT')
                    @foreach (\App\Channels\StockAllocator::remainderLabels() as $key => $label)
                        <label class="flex items-start gap-2 text-xs text-ink-700">
                            <input type="radio" name="remainder" value="{{ $key }}" @checked($remainder === $key) class="mt-0.5 border-ink-300 text-ink-950 focus:ring-ink-950">
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                    <div class="flex justify-end">
                        <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan</x-ui.button>
                    </div>
                </form>
            @else
                <p class="mt-3 text-sm">{{ \App\Channels\StockAllocator::remainderLabels()[$remainder] }}</p>
            @endif
        </div>
    </div>

    <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-5" data-allocation-overrides>
        <h2 class="text-sm font-semibold text-ink-950">Jatah per SKU</h2>
        <p class="mt-1 text-xs text-ink-500">Mengalahkan jatah bawaan toko untuk SKU itu. Paket tidak bisa diberi jatah sendiri.</p>

        @if ($canUpdate && $accounts->isNotEmpty())
            <form method="POST" action="{{ route('admin.channels.allocations.overrides.store') }}" class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-center">
                @csrf
                <x-ui.select name="channel_account_id" class="sm:w-48">
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                    @endforeach
                </x-ui.select>
                <x-text-input name="sku" placeholder="SKU" class="sm:w-40" :value="old('sku')" />
                <x-ui.select name="mode" class="sm:w-36">
                    <option value="percent">Persen</option>
                    <option value="fixed">Jumlah tetap</option>
                </x-ui.select>
                <x-text-input name="value" type="number" min="0" step="1" class="sm:w-28" />
                <x-ui.button type="submit" variant="secondary" size="sm" icon="plus">Tambah</x-ui.button>
            </form>
            <x-input-error :messages="$errors->get('sku')" class="mt-2" />
        @endif

        @if ($overrides->isEmpty())
            <p class="mt-3 text-xs text-ink-500">Belum ada jatah per SKU.</p>
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Toko</th>
                            <th>SKU</th>
                            <th>Jatah</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($overrides as $override)
                            <tr data-allocation-override="{{ $override->id }}">
                                <td class="text-sm">{{ $override->account?->name }}</td>
                                <td class="text-sm"><span class="font-mono">{{ $override->product?->sku }}</span> <span class="text-ink-500">{{ $override->product?->name }}</span></td>
                                <td class="text-sm">{{ \App\Models\ChannelStockAllocation::describe($override->mode, $override->value) }}</td>
                                <td class="text-right">
                                    @if ($canUpdate)
                                        <form method="POST" action="{{ route('admin.channels.allocations.overrides.destroy', $override) }}">
                                            @csrf
                                            @method('DELETE')
                                            <x-ui.button type="submit" variant="ghost" size="sm" icon="trash">Hapus</x-ui.button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="rounded-2xl border border-ink-100 bg-white p-5" data-allocation-preview>
        <h2 class="text-sm font-semibold text-ink-950">Pratinjau pembagian</h2>
        <form method="GET" action="{{ route('admin.channels.allocations.index') }}" class="mt-3 flex gap-2">
            <x-text-input name="sku" placeholder="SKU barang atau paket" class="sm:w-60" :value="request('sku')" />
            <x-ui.button type="submit" variant="secondary" size="sm" icon="search">Lihat</x-ui.button>
        </form>

        @if (request()->filled('sku') && ! $previewProduct)
            <p class="mt-3 text-xs text-red-700">SKU tidak ditemukan.</p>
        @elseif ($preview)
            <p class="mt-3 text-xs text-ink-600">
                <span class="font-mono">{{ $previewProduct->sku }}</span>: tersedia <span data-preview-available>{{ number_format($preview['available'], 0, ',', '.') }}</span> unit.
            </p>
            @if ($participants->isEmpty())
                <p class="mt-2 text-xs text-ink-500">Belum ada toko yang kirim stoknya menyala.</p>
            @else
                <table class="erp-table mt-2">
                    <thead><tr><th>Toko</th><th class="text-right">Ditawarkan</th></tr></thead>
                    <tbody>
                        @foreach ($participants as $account)
                            <tr data-preview-share="{{ $account->id }}">
                                <td class="text-sm">{{ $account->name }}</td>
                                <td class="text-right text-sm tabular-nums">{{ number_format($preview['shares'][$account->id] ?? 0, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    </div>
</x-app-layout>
