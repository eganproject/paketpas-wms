<x-app-layout title="Detail Penerimaan Retur">
    <x-ui.page-header :title="$return->code" :status="$return->statusLabel()" :status-variant="$return->statusVariant()"
                      :subtitle="$return->date->translatedFormat('d F Y').' · '.$return->sender"
                      :back="route('admin.returns.index')">
        <x-slot name="actions">
            @if ($return->isEditable())
                @if ($return->requiresResiScan() && ! $return->isResiVerified())
                    @can('returns.scan')
                        <x-ui.button :href="route('admin.returns.scan', $return)" icon="search">Scan Resi Retur</x-ui.button>
                    @endcan
                @elseif (auth()->user()->can('returns.post'))
                    <form method="POST" action="{{ route('admin.returns.submit', $return) }}">
                        @csrf
                        <x-ui.button type="submit" :icon="auth()->user()->can('returns.approve') ? 'check' : 'clock'"
                                     :data-confirm="auth()->user()->can('returns.approve') ? 'Setujui penerimaan retur ini?' : null"
                                     data-confirm-text="Stok bertambah sekarang dan dokumen tidak bisa dibatalkan."
                                     data-confirm-button="Ya, setujui">
                            {{ auth()->user()->can('returns.approve') ? 'Setujui & Tambah Stok' : 'Ajukan Persetujuan' }}
                        </x-ui.button>
                    </form>
                @endif

                @can('returns.update')
                    <x-ui.button :href="route('admin.returns.edit', $return)" variant="secondary" icon="pencil">Ubah</x-ui.button>
                @endcan
                @can('returns.delete')
                    <x-ui.confirm-delete :action="route('admin.returns.destroy', $return)"
                                         title="Hapus dokumen retur ini?"
                                         :description="'Draft '.$return->code.' akan dihapus permanen.'" />
                @endcan
            @else
                @include('admin.partials.approval-actions', ['document' => $return, 'prefix' => 'returns'])
            @endif
        </x-slot>
    </x-ui.page-header>

    @if ($neverShipped)
        <div class="mb-4 flex items-start gap-2.5 rounded-lg bg-amber-100 px-4 py-3 text-sm text-amber-900">
            <x-icon name="warning" class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" />
            <span>{{ $neverShipped }}</span>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            {{-- Verifikasi resi --}}
            @if ($return->requiresResiScan())
                <div class="overflow-hidden rounded-2xl border {{ $return->isResiVerified() ? 'border-emerald-200 bg-emerald-50' : 'border-ink-100 bg-white' }} p-5 sm:p-6">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="flex items-start gap-3">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl {{ $return->isResiVerified() ? 'bg-green-100 text-green-700' : 'bg-control text-ink-700' }}">
                                <x-icon :name="$return->isResiVerified() ? 'check-circle' : 'key'" class="h-5 w-5" />
                            </span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold {{ $return->isResiVerified() ? 'text-emerald-800' : 'text-ink-950' }}">
                                    {{ $return->isResiVerified() ? 'Resi retur terverifikasi' : 'Resi retur belum discan' }}
                                </p>
                                <p class="mt-0.5 break-all text-xs {{ $return->isResiVerified() ? 'text-emerald-700/80' : 'text-ink-500' }}">
                                    Resi <span class="font-mono">{{ $return->tracking_number }}</span>
                                    @if ($return->isResiVerified())
                                        &middot; {{ $return->resi_verified_at->translatedFormat('d M Y H:i') }}
                                    @endif
                                </p>
                            </div>
                        </div>

                        @if ($return->isEditable())
                            @can('returns.scan')
                                <x-ui.button :href="route('admin.returns.scan', $return)" variant="secondary" size="sm" icon="search">
                                    Buka Panel Scan
                                </x-ui.button>
                            @endcan
                        @endif
                    </div>
                </div>
            @endif

            {{-- Baris barang --}}
            <x-ui.card title="Barang Retur"
                       :subtitle="$return->items->count().' baris · '.$return->goodQuantity().' layak jual · '.$return->damagedQuantity().' rusak · '.$return->missingQuantity().' hilang'"
                       padding="p-0">
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                <th><span class="inline-flex items-center gap-1">Kondisi <x-ui.hint text="Baik = kembali ke stok jual. Rusak = masuk catatan Barang Rusak, tidak bisa dijual." /></span></th>
                                <th class="text-right">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($return->items as $item)
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.products.show', $item->product) }}"
                                           class="text-sm font-medium text-ink-950 underline-offset-4 hover:underline">
                                            {{ $item->product->name }}
                                        </a>
                                        <div class="mt-1"><x-ui.sku :value="$item->product->sku" /></div>
                                        @if ($item->note)
                                            <p class="mt-0.5 text-[11px] text-ink-500">{{ $item->note }}</p>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="flex flex-wrap gap-1.5">
                                            @if ($item->good_quantity > 0)
                                                <x-ui.badge variant="success" icon="check-circle">{{ $item->good_quantity }} layak jual</x-ui.badge>
                                            @endif
                                            @if ($item->damaged_quantity > 0)
                                                <x-ui.badge variant="danger" icon="warning">{{ $item->damaged_quantity }} rusak</x-ui.badge>
                                            @endif
                                            @if ($item->hasMissing())
                                                <x-ui.badge variant="warning" icon="x-circle">{{ $item->missingQuantity() }} hilang</x-ui.badge>
                                            @endif
                                            @unless ($item->isChecked())
                                                <x-ui.badge variant="neutral">Belum diperiksa</x-ui.badge>
                                            @endunless
                                        </div>
                                    </td>
                                    <td class="text-right">
                                        <span class="text-sm font-semibold text-ink-950">{{ number_format($item->quantity, 0, ',', '.') }}</span>
                                        <span class="text-xs text-ink-400">{{ $item->product->unit }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($return->damagedQuantity() > 0 || $return->hasMissing())
                    <div class="flex items-start gap-2.5 border-t border-amber-100 bg-amber-50 px-5 py-3.5 text-xs text-amber-800 sm:px-6">
                        <x-icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" />
                        <span>
                            @if ($return->damagedQuantity() > 0)
                                {{ $return->damagedQuantity() }} unit rusak tidak ditambahkan ke stok siap jual, tetapi tetap tercatat.
                            @endif
                            @if ($return->hasMissing())
                                {{ $return->missingQuantity() }} unit tercatat pada resi namun tidak ditemukan di dalam paket.
                            @endif
                        </span>
                    </div>
                @endif
            </x-ui.card>

            {{-- Barang bukan milik kita: bukti untuk klaim, tidak masuk stok --}}
            @if ($return->foreignItems->isNotEmpty())
                <x-ui.card title="Barang Bukan Milik Kita"
                           :subtitle="$return->foreignItems->count().' baris · '.$return->foreignQuantity().' unit · tidak masuk stok'"
                           padding="p-0">
                    <x-slot name="actions">
                        <x-ui.badge :variant="$return->foreignStatusVariant()">{{ $return->foreignStatusLabel() }}</x-ui.badge>
                    </x-slot>

                    <ul class="divide-y divide-ink-100">
                        @foreach ($return->foreignItems as $foreign)
                            <li class="flex items-center gap-3 px-5 py-3 sm:px-6">
                                @if ($foreign->photoUrl())
                                    <a href="{{ $foreign->photoUrl() }}" target="_blank" rel="noopener" class="shrink-0">
                                        <img src="{{ $foreign->photoUrl() }}" alt="Foto {{ $foreign->description }}"
                                             class="h-14 w-14 rounded-lg object-cover ring-1 ring-ink-100">
                                    </a>
                                @else
                                    <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-lg bg-control text-[11px] text-ink-400">Tanpa foto</span>
                                @endif
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-ink-950">{{ $foreign->description }}</p>
                                    <p class="text-xs text-ink-500">Dicatat {{ $foreign->created_at?->translatedFormat('d M Y H:i') }}</p>
                                </div>
                                <span class="shrink-0 text-sm font-semibold text-ink-950">{{ number_format($foreign->quantity, 0, ',', '.') }}
                                    <span class="text-xs font-normal text-ink-400">unit</span></span>
                            </li>
                        @endforeach
                    </ul>

                    <div class="border-t border-ink-100 px-5 py-4 sm:px-6">
                        @can('returns.post')
                            <form method="POST" action="{{ route('admin.returns.foreign.followup', $return) }}" class="space-y-3">
                                @csrf
                                @method('PUT')
                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                    <label class="block text-xs text-ink-500">
                                        Tindak lanjut
                                        <select name="foreign_status" class="form-control mt-1">
                                            @foreach (\App\Models\ReturnReceipt::foreignStatuses() as $value => $label)
                                                <option value="{{ $value }}" @selected($return->foreign_status === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label class="block text-xs text-ink-500 sm:col-span-2">
                                        Catatan
                                        <input type="text" name="foreign_note" maxlength="1000" value="{{ old('foreign_note', $return->foreign_note) }}"
                                               placeholder="mis. Klaim TikTok no. 123, barang dikembalikan ke kurir"
                                               class="form-control mt-1">
                                    </label>
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="text-[11px] text-ink-400">
                                        @if ($return->foreign_updated_at)
                                            Terakhir diubah {{ $return->foreign_updated_at->translatedFormat('d M Y H:i') }}
                                        @endif
                                    </p>
                                    <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan Tindak Lanjut</x-ui.button>
                                </div>
                            </form>
                        @else
                            <p class="text-sm text-ink-600">{{ $return->foreign_note ?: 'Belum ada catatan tindak lanjut.' }}</p>
                        @endcan
                    </div>
                </x-ui.card>
            @endif

            @if ($return->note)
                <x-ui.card title="Catatan">
                    <p class="whitespace-pre-line text-sm text-ink-600">{{ $return->note }}</p>
                </x-ui.card>
            @endif
        </div>

        <x-ui.card title="Status Dokumen">
            <div class="space-y-5">
                @include('admin.partials.approval-status', ['document' => $return])

                @if ($return->isEditable() && ! $return->isReadyToPost())
                    <ul class="space-y-2">
                        @foreach ($return->postingBlockers() as $blocker)
                            <li class="flex items-start gap-2 text-xs text-ink-600">
                                <x-icon name="warning" class="mt-px h-3.5 w-3.5 shrink-0 text-amber-500" />
                                {{ $blocker }}
                            </li>
                        @endforeach
                    </ul>
                @endif

                <dl class="space-y-3 border-t border-ink-100 pt-4 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Asal</dt>
                        <dd class="font-medium text-ink-950">{{ $return->isMarketplace() ? $return->marketplace : 'Non-marketplace' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Alasan</dt>
                        <dd class="text-right font-medium text-ink-950">{{ $return->reason ?: '—' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-ink-500">Resi retur</dt>
                        <dd class="break-all text-right font-mono text-xs text-ink-950">{{ $return->tracking_number ?: 'Tanpa resi' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-ink-500">Nomor pesanan</dt>
                        <dd class="break-all text-right font-mono text-xs text-ink-950">{{ $return->reference ?: '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Dibuat oleh</dt>
                        <dd class="font-medium text-ink-950">{{ $return->user?->name ?? '—' }}</dd>
                    </div>
                </dl>
            </div>
        </x-ui.card>
    </div>
</x-app-layout>
