<x-app-layout title="Pemetaan SKU Marketplace">
    <x-ui.page-header title="Pemetaan SKU" icon="tag"
                      subtitle="Pasangkan produk/varian di toko ke SKU internal. Hanya listing yang terpasang yang dikirim stoknya.">
        @can('channels.map')
            <x-slot:actions>
                <form method="POST" action="{{ route('admin.channels.listings.auto-match') }}">
                    @csrf
                    @if (request('account'))
                        <input type="hidden" name="account" value="{{ request('account') }}">
                    @endif
                    <x-ui.button type="submit" variant="secondary" icon="refresh">Cocokkan otomatis lewat SKU</x-ui.button>
                </form>
            </x-slot:actions>
        @endcan
    </x-ui.page-header>

    <div class="mb-5 grid gap-3 sm:grid-cols-3">
        <x-ui.stat-card label="Listing aktif" :value="number_format($stats['total'])" icon="tag" />
        <x-ui.stat-card label="Belum dipetakan" :value="number_format($stats['unmapped'])" icon="warning"
                        :href="route('admin.channels.listings.index', array_filter(['account' => request('account'), 'status' => 'unmapped']))" />
        <x-ui.stat-card label="Dipasangkan manual" :value="number_format($stats['manual'])" icon="pencil"
                        :href="route('admin.channels.listings.index', array_filter(['account' => request('account'), 'status' => 'manual']))" />
    </div>

    <x-input-error :messages="$errors->get('sku')" class="mb-3" />

    <form method="GET" action="{{ route('admin.channels.listings.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 sm:flex-row sm:items-center">
        <div class="relative flex-1">
            <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                <x-icon name="search" class="h-4 w-4" />
            </span>
            <x-text-input type="search" name="search" :value="request('search')"
                          placeholder="Cari nama produk, varian, atau SKU..." class="pl-8" />
        </div>
        <x-ui.select name="account" class="sm:w-52">
            <option value="">Semua toko</option>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}" @selected((int) request('account') === $account->id)>{{ $account->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="status" class="sm:w-44">
            <option value="">Semua listing</option>
            <option value="unmapped" @selected(request('status') === 'unmapped')>Belum dipetakan</option>
            <option value="mapped" @selected(request('status') === 'mapped')>Sudah dipetakan</option>
            <option value="auto" @selected(request('status') === 'auto')>Cocok otomatis</option>
            <option value="manual" @selected(request('status') === 'manual')>Manual</option>
            <option value="removed" @selected(request('status') === 'removed')>Hilang dari toko</option>
        </x-ui.select>
        <x-ui.button type="submit" variant="secondary" icon="filter">Terapkan</x-ui.button>
    </form>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($listings->isEmpty())
            <x-ui.empty-state icon="tag" title="Tidak ada listing"
                              description="Listing muncul setelah katalog toko ditarik. Ubah filter bila sedang menyaring." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Produk di toko</th>
                            <th>SKU toko</th>
                            <th>SKU internal</th>
                            <th class="text-right">Stok toko</th>
                            @can('channels.map')<th class="text-right">Pasangkan</th>@endcan
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($listings as $listing)
                            <tr class="align-top" data-listing="{{ $listing->id }}">
                                <td class="min-w-64">
                                    <p class="text-sm font-medium text-ink-950">{{ $listing->title ?: 'Tanpa nama' }}</p>
                                    <p class="text-xs text-ink-500">
                                        @if ($listing->variant_name) {{ $listing->variant_name }} · @endif
                                        {{ $listing->account?->name }}
                                        @if ($listing->removed_at) · <span class="text-rose-700">hilang dari toko</span> @endif
                                    </p>
                                </td>
                                <td>
                                    @if ($listing->external_sku)
                                        <x-ui.sku :value="$listing->external_sku" variant="outline" />
                                    @else
                                        <span class="text-xs text-ink-400">kosong</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($listing->product)
                                        <x-ui.sku :value="$listing->product->sku" />
                                        <x-ui.badge :variant="$listing->match_type === 'manual' ? 'purple' : 'success'" class="ml-1">
                                            {{ $listing->match_type === 'manual' ? 'Manual' : 'Otomatis' }}
                                        </x-ui.badge>
                                        <p class="mt-0.5 text-xs text-ink-500">{{ $listing->product->name }}</p>
                                    @else
                                        <x-ui.badge variant="warning">Belum dipetakan</x-ui.badge>
                                    @endif
                                </td>
                                <td class="text-right text-sm tabular-nums">{{ $listing->channel_stock ?? '—' }}</td>
                                @can('channels.map')
                                    <td>
                                        <div class="flex items-center justify-end gap-1">
                                            <form method="POST" action="{{ route('admin.channels.listings.update', $listing) }}" class="flex items-center gap-1">
                                                @csrf
                                                @method('PUT')
                                                <x-text-input name="sku" placeholder="SKU internal" class="w-36 font-mono" required
                                                              :value="$listing->match_type === 'manual' ? $listing->product?->sku : ''" />
                                                <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan SKU</x-ui.button>
                                            </form>
                                            @if ($listing->match_type === 'manual')
                                                <form method="POST" action="{{ route('admin.channels.listings.reset', $listing) }}"
                                                      data-confirm="Kembalikan ke pencocokan otomatis?"
                                                      data-confirm-text="SKU yang dipilih manual untuk produk toko ini dilepas, lalu dicocokkan otomatis lagi."
                                                      data-confirm-button="Ya, kembalikan">
                                                    @csrf
                                                    @method('DELETE')
                                                    <x-ui.button type="submit" variant="ghost" size="sm" title="Kembali ke cocok otomatis">Kembalikan ke otomatis</x-ui.button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                @endcan
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-ui.pagination :paginator="$listings" />
        @endif
    </div>
</x-app-layout>
