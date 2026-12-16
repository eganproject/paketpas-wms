<x-app-layout :title="$outbound->isMarketplace() ? 'Pengiriman Pesanan' : 'Detail Penjualan Manual'">
    <x-ui.page-header :title="$outbound->code" :status="$outbound->statusLabel()" :status-variant="$outbound->statusVariant()"
                      :subtitle="$outbound->date->translatedFormat('d F Y').' · '.$outbound->recipient"
                      :back="$outbound->isMarketplace() ? route('admin.orders.index') : route('admin.outbounds.index')">
        <x-slot name="actions">
            @if ($outbound->isEditable())
                @if ($outbound->usesPackingFlow() && ! $outbound->isReadyToPost())
                    @can('outbounds.scan')
                        <x-ui.button :href="route('admin.outbounds.scan', $outbound)" icon="scan">Lanjutkan Scan</x-ui.button>
                    @endcan
                @elseif ($outbound->usesPackingFlow() && $outbound->status === \App\Models\Outbound::STATUS_DRAFT && ! $outbound->isMarketplace())
                    {{-- Penjualan manual yang sudah lewat QC Kemas: diproses di Serah Terima. --}}
                    @can('outbounds.post')
                        <x-ui.button :href="route('admin.outbounds.handover')" icon="truck">Buka Serah Terima</x-ui.button>
                    @endcan
                @elseif (auth()->user()->can('outbounds.post'))
                    <form method="POST" action="{{ route('admin.outbounds.submit', $outbound) }}">
                        @csrf
                        <x-ui.button type="submit" :icon="auth()->user()->can('outbounds.approve') ? 'check' : 'clock'"
                                     :data-confirm="auth()->user()->can('outbounds.approve') ? 'Setujui pengiriman ini?' : null"
                                     data-confirm-text="Stok berkurang sekarang dan dokumen tidak bisa dibatalkan."
                                     data-confirm-button="Ya, setujui">
                            {{ auth()->user()->can('outbounds.approve') ? 'Setujui & Kurangi Stok' : 'Ajukan Persetujuan' }}
                        </x-ui.button>
                    </form>
                @endif

                @if (! $outbound->isMarketplace() && ! $outbound->isResiVerified() && $outbound->status === \App\Models\Outbound::STATUS_DRAFT)
                    @can('outbounds.scan')
                        <x-ui.button :href="route('admin.outbounds.marketplace', ['outbound' => $outbound->id])" variant="secondary" icon="scan">Kemas di QC Kemas</x-ui.button>
                    @endcan
                @endif

                @can('outbounds.update')
                    <x-ui.button :href="route('admin.outbounds.edit', $outbound)" variant="secondary" icon="pencil">Ubah</x-ui.button>
                @endcan
                @can('outbounds.delete')
                    @unless ($outbound->wasReversed())
                    <x-ui.confirm-delete :action="route('admin.outbounds.destroy', $outbound)"
                                         title="Hapus dokumen ini?"
                                         :description="'Draft '.$outbound->code.' akan dihapus permanen.'" />
                    @endunless
                @endcan
            @else
                @include('admin.partials.approval-actions', ['document' => $outbound, 'prefix' => 'outbounds'])
            @endif
        </x-slot>
    </x-ui.page-header>

    @if ($outbound->wasReversed())
        <div class="mb-4 flex items-start gap-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
            <x-icon name="warning" class="mt-0.5 h-5 w-5 shrink-0 text-rose-600" />
            <p>Paket ini pernah diserahkan ke kurir lalu pesanannya dibatalkan pada {{ $outbound->reversed_at->translatedFormat('d M Y H:i') }}. Stoknya sudah dikembalikan. Dokumen disimpan sebagai jejak kartu stok.</p>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            {{-- Status verifikasi marketplace --}}
            @if ($outbound->isMarketplace())
                <div class="overflow-hidden rounded-2xl border {{ $outbound->isReadyToPost() ? 'border-emerald-200 bg-emerald-50' : 'border-ink-100 bg-white' }} p-5 sm:p-6">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="flex items-start gap-3">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl {{ $outbound->isReadyToPost() ? 'bg-green-100 text-green-700' : 'bg-control text-ink-700' }}">
                                <x-icon :name="$outbound->isReadyToPost() ? 'check-circle' : 'shield'" class="h-5 w-5" />
                            </span>
                            <div>
                                <p class="text-sm font-semibold {{ $outbound->isReadyToPost() ? 'text-emerald-800' : 'text-ink-950' }}">
                                    {{ $outbound->isPosted() ? 'Terverifikasi & terkirim' : ($outbound->isReadyToPost() ? 'Verifikasi selesai' : 'Verifikasi scan belum selesai') }}
                                </p>
                                <p class="mt-0.5 text-xs {{ $outbound->isReadyToPost() ? 'text-emerald-700/80' : 'text-ink-500' }}">
                                    Pengiriman {{ $outbound->marketplace }} &middot; resi
                                    <span class="font-mono">{{ $outbound->tracking_number }}</span>
                                </p>
                            </div>
                        </div>

                        @if ($outbound->isEditable())
                            @can('outbounds.scan')
                                <x-ui.button :href="route('admin.outbounds.scan', $outbound)" variant="secondary" size="sm" icon="search">
                                    Buka Panel Scan
                                </x-ui.button>
                            @endcan
                        @endif
                    </div>

                    <div class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="flex items-center gap-2.5 rounded-xl bg-white/70 p-3 ring-1 ring-inset ring-ink-100">
                            <x-icon :name="$outbound->isResiVerified() ? 'check-circle' : 'x-circle'"
                                    class="h-4 w-4 shrink-0 {{ $outbound->isResiVerified() ? 'text-emerald-600' : 'text-ink-300' }}" />
                            <div class="min-w-0">
                                <p class="text-xs font-medium text-ink-950">Scan resi</p>
                                <p class="text-[11px] text-ink-500">
                                    {{ $outbound->isResiVerified()
                                        ? 'Terverifikasi '.$outbound->resi_verified_at->translatedFormat('d M Y H:i')
                                        : 'Belum discan' }}
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2.5 rounded-xl bg-white/70 p-3 ring-1 ring-inset ring-ink-100">
                            <x-icon :name="$outbound->isFullyScanned() ? 'check-circle' : 'x-circle'"
                                    class="h-4 w-4 shrink-0 {{ $outbound->isFullyScanned() ? 'text-emerald-600' : 'text-ink-300' }}" />
                            <div class="min-w-0">
                                <p class="text-xs font-medium text-ink-950">Scan barang</p>
                                <p class="text-[11px] text-ink-500">
                                    {{ $outbound->totalScanned() }} dari {{ $outbound->totalQuantity() }} unit discan
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{--
                Paket yang dipesan.

                Baris barang di bawah sudah berupa isinya, karena itulah yang
                benar-benar turun dari rak. Tanpa kartu ini dokumennya hanya
                berupa daftar barang lepas, dan tidak ada yang bisa menjawab
                kenapa ada tiga botol oli di paket yang pembelinya memesan dua
                paket servis.

                Susunannya dibaca dari salinan yang disimpan saat dokumen
                dibentuk, bukan dari resep yang berlaku sekarang — resep bisa
                berubah, sedangkan yang sudah dikirim tidak.
            --}}
            @if ($outbound->bundles->isNotEmpty())
                <x-ui.card title="Paket yang Dipesan"
                           :subtitle="$outbound->bundles->count().' paket · sudah dipecah menjadi baris barang di bawah'"
                           padding="p-0">
                    <div class="divide-y divide-ink-50">
                        @foreach ($outbound->bundles as $bundle)
                            <div class="px-6 py-4">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2">
                                            <x-ui.badge variant="dark" icon="sparkles">Paket</x-ui.badge>
                                            <p class="truncate text-sm font-medium text-ink-950">
                                                {{ $bundle->bundle?->name ?? 'Paket sudah dihapus' }}
                                            </p>
                                        </div>
                                        @if ($bundle->bundle)
                                            <div class="mt-1"><x-ui.sku :value="$bundle->bundle->sku" /></div>
                                        @endif
                                    </div>
                                    <span class="shrink-0 text-sm font-semibold text-ink-950">
                                        &times;{{ $bundle->quantity }}
                                    </span>
                                </div>

                                <ul class="mt-3 space-y-1.5 border-l-2 border-ink-100 pl-4">
                                    @foreach ($bundle->composition as $line)
                                        <li class="flex items-center justify-between gap-3 text-xs">
                                            <span class="min-w-0 truncate text-ink-600">
                                                <span class="font-mono text-ink-400">{{ $line['sku'] }}</span>
                                                &middot; {{ $line['name'] }}
                                            </span>
                                            <span class="shrink-0 text-ink-500">
                                                {{ $line['quantity'] }} &times; {{ $bundle->quantity }} =
                                                <span class="font-semibold text-ink-950">{{ $line['quantity'] * $bundle->quantity }}</span>
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                </x-ui.card>
            @endif

            {{-- Baris barang --}}
            <x-ui.card title="Baris Barang"
                       :subtitle="$outbound->items->count().' baris · total '.number_format($outbound->totalQuantity(), 0, ',', '.').' unit'"
                       padding="p-0">
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                @if ($outbound->isMarketplace())
                                    <th class="text-center"><span class="inline-flex items-center gap-1">Discan <x-ui.hint text="Unit yang sudah discan di QC Kemas dibanding jumlah yang harus dikirim." /></span></th>
                                @endif
                                <th class="text-right">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($outbound->items as $item)
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.products.show', $item->product) }}"
                                           class="text-sm font-medium text-ink-950 underline-offset-4 hover:underline">
                                            {{ $item->product->name }}
                                        </a>
                                        <div class="mt-1"><x-ui.sku :value="$item->product->sku" /></div>
                                    </td>
                                    @if ($outbound->isMarketplace())
                                        <td class="text-center">
                                            <x-ui.badge :variant="$item->isFullyScanned() ? 'success' : 'neutral'">
                                                {{ $item->scanned_quantity }}/{{ $item->quantity }}
                                            </x-ui.badge>
                                        </td>
                                    @endif
                                    <td class="text-right">
                                        <span class="text-sm font-semibold text-ink-950">{{ number_format($item->quantity, 0, ',', '.') }}</span>
                                        <span class="text-xs text-ink-400">{{ $item->product->unit }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>

            @if ($outbound->sale_amount !== null)
                <x-ui.card title="Total Harga Jual">
                    <p class="text-lg font-semibold tabular-nums text-ink-950">Rp {{ number_format((float) $outbound->sale_amount, 0, ',', '.') }}</p>
                </x-ui.card>
            @endif

            @if ($outbound->note)
                <x-ui.card title="Catatan">
                    <p class="whitespace-pre-line text-sm text-ink-600">{{ $outbound->note }}</p>
                </x-ui.card>
            @endif
        </div>

        <x-ui.card title="Status Dokumen">
            <div class="space-y-5">
                @include('admin.partials.approval-status', ['document' => $outbound])

                @if ($outbound->isEditable() && ! $outbound->isReadyToPost())
                    <ul class="space-y-2">
                        @foreach ($outbound->postingBlockers() as $blocker)
                            <li class="flex items-start gap-2 text-xs text-ink-600">
                                <x-icon name="warning" class="mt-px h-3.5 w-3.5 shrink-0 text-amber-500" />
                                {{ $blocker }}
                            </li>
                        @endforeach
                    </ul>
                @endif

                <dl class="space-y-3 border-t border-ink-100 pt-4 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Jenis</dt>
                        <dd class="font-medium text-ink-950">{{ $outbound->isMarketplace() ? $outbound->marketplace : 'Reguler' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-ink-500">Resi</dt>
                        <dd class="break-all text-right font-mono text-xs text-ink-950">{{ $outbound->tracking_number ?: '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Dibuat oleh</dt>
                        <dd class="font-medium text-ink-950">{{ $outbound->user?->name ?? '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Dibuat pada</dt>
                        <dd class="font-medium text-ink-950">{{ $outbound->created_at->translatedFormat('d M Y H:i') }}</dd>
                    </div>
                </dl>
            </div>
        </x-ui.card>
    </div>
</x-app-layout>
