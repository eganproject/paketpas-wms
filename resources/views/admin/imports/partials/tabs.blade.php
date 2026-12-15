{{--
    Tab halaman Import Resi: riwayat berkas import, dan pintasan ke Pesanan
    tempat data resinya kini tampil (halaman Data Resi lama digabung ke sana).

    Keduanya satu menu ("Import Resi"), jadi tab ini bukan pengulang menu
    samping — riwayat tidak punya menunya sendiri.
--}}
@php
    $tabs = [
        ['label' => 'Lihat di Pesanan', 'icon' => 'shopping-cart', 'href' => route('admin.orders.index'), 'active' => false, 'count' => null,
            'hint' => 'Resi hasil import beserta barang, ekspedisi, dan kecocokan SKU-nya kini tampil di Pesanan.'],
        ['label' => 'Riwayat Import', 'icon' => 'clock', 'href' => route('admin.imports.batches'), 'active' => request()->routeIs('admin.imports.batches'), 'count' => $batchCount ?? null,
            'hint' => 'Daftar berkas TikTok Shop dan Shopee yang pernah diunggah. Menghapus satu berkas ikut menghapus seluruh resinya.'],
    ];
@endphp

<nav data-import-tabs aria-label="Bagian Import Resi"
     class="scrollbar-none mb-5 flex gap-1 overflow-x-auto border-b border-ink-200 text-sm">
    @foreach ($tabs as $tab)
        <a href="{{ $tab['href'] }}" @if ($tab['active']) aria-current="page" @endif
           data-hint-title="{{ $tab['label'] }}" data-hint="{{ $tab['hint'] }}"
           @class([
               '-mb-px inline-flex items-center gap-1.5 whitespace-nowrap border-b-2 px-3 py-2',
               'border-brand-500 font-medium text-ink-950' => $tab['active'],
               'border-transparent text-ink-500 hover:text-ink-700' => ! $tab['active'],
           ])>
            <x-icon :name="$tab['icon']" class="h-4 w-4" />
            {{ $tab['label'] }}
            @if ($tab['count'] !== null)
                <span class="text-xs text-ink-400">{{ number_format($tab['count'], 0, ',', '.') }}</span>
            @endif
        </a>
    @endforeach
</nav>
