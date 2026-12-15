{{--
    Layar hitung stok opname.

    Petugas berjalan di gudang sambil membawa layar ini: scan barcode untuk
    melompat ke barangnya, ketik hasil hitung, lanjut. Yang belum dihitung
    tetap NULL — rak kosong ("0") adalah temuan, dan itu berbeda dari
    "belum sempat dihitung".
--}}
<x-app-layout title="Hitung Stok Opname">
    <x-ui.page-header :title="$opname->code" :status="$opname->statusLabel()" :status-variant="$opname->statusVariant()"
                      :subtitle="$opname->scopeLabel().' · '.$opname->date->translatedFormat('d F Y')"
                      :back="route('admin.opnames.index')">
        <x-slot name="actions">
            @if ($opname->isEditable())
                {{-- Jalur utama saat menghitung: satu kolom, tanpa gulir. --}}
                @can('opnames.update')
                    <x-ui.button :href="route('admin.opnames.station', $opname)" variant="secondary" icon="search">
                        Stasiun Hitung
                    </x-ui.button>
                @endcan

                @can('opnames.post')
                    <form method="POST" action="{{ route('admin.opnames.submit', $opname) }}">
                        @csrf
                        <x-ui.button type="submit" :icon="auth()->user()->can('opnames.approve') ? 'check' : 'clock'"
                                     :data-confirm="auth()->user()->can('opnames.approve') ? 'Terapkan hasil hitung ini?' : null"
                                     data-confirm-text="Saldo stok langsung disamakan dengan hasil hitung dan tidak bisa dibatalkan."
                                     data-confirm-button="Ya, terapkan">
                            {{ auth()->user()->can('opnames.approve') ? 'Setujui & Ubah Stok' : 'Ajukan Persetujuan' }}
                        </x-ui.button>
                    </form>
                @endcan
            @else
                @can('opnames.export')
                    {{-- data-no-ajax: unduhan berkas tidak boleh lewat navigasi AJAX. --}}
                    <x-ui.button :href="route('admin.opnames.export', $opname)"
                                 variant="secondary" icon="document" data-no-ajax>
                        Unduh Excel
                    </x-ui.button>
                @endcan

                @include('admin.partials.approval-actions', ['document' => $opname, 'prefix' => 'opnames'])
            @endif
        </x-slot>
    </x-ui.page-header>

    @php
        // Satu query agregat, dipakai seluruh halaman.
        $summary = $opname->summary();
        $contributors = $opname->contributors();

        $total = $summary['total'];
        $counted = $summary['counted'];
        $variance = $summary['variance'];
        $accuracy = $opname->accuracyPercentage();
        $accuracyTone = $accuracy >= 95 ? 'emerald' : ($accuracy >= 80 ? 'amber' : 'red');

        /*
            Selama sesi masih berjalan, saldo tercatat tidak diperlihatkan
            kepada siapa pun yang menghitung — angka sistem yang terlihat
            membuat petugas menyalinnya alih-alih benar-benar menghitung.

            Angka selisihnya tetap terbuka bagi yang berwenang menyetujui:
            merekalah yang menilai hasil, bukan yang mengumpulkannya. Setelah
            sesi terkunci, semuanya terbuka untuk semua yang boleh melihat.
        */
        $reveal = $maySeeVariance;
    @endphp

    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
        <x-ui.stat-card label="Progres Hitung" info="Barang yang sudah dihitung dibanding seluruh barang di sesi ini." :value="$counted.'/'.$total" icon="check-circle" accent
                        :hint="$opname->progressPercentage().'% SKU sudah dihitung'" />
        <x-ui.stat-card label="Belum Dihitung" :value="$total - $counted" icon="clock"
                        hint="Barisnya tidak akan mengubah stok" />

        @if ($reveal)
            <x-ui.stat-card label="Lebih" info="Total unit yang ternyata lebih banyak dari catatan sistem." :value="'+'.number_format($summary['surplus'], 0, ',', '.')"
                            icon="trending-up" :hint="$variance.' SKU berselisih'" />
            <x-ui.stat-card label="Kurang" info="Total unit yang ternyata lebih sedikit dari catatan sistem." :value="'-'.number_format($summary['shortage'], 0, ',', '.')"
                            icon="warning" hint="Unit yang hilang dari catatan" />
        @else
            <x-ui.stat-card label="Petugas" :value="$contributors->count()" icon="users"
                            hint="Mengerjakan sesi ini" />
            <x-ui.stat-card label="Selisih" info="Selisih baru terlihat setelah sesi ditutup, supaya penghitung tidak terpengaruh angka sistem." value="—" icon="lock"
                            hint="Terbuka setelah hasil diajukan" />
        @endif
    </div>

    <div class="mt-5 grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @if ($opname->isEditable())
                {{--
                    Scan melompat ke barisnya bila ada di halaman ini; bila
                    tidak, pencariannya dilanjutkan ke server alih-alih buntu.
                --}}
                <div x-data="opnameCounter({
                        url: '{{ route('admin.opnames.station.count', $opname) }}',
                        searchUrl: '{{ route('admin.opnames.show', ['opname' => $opname->id, 'filter' => request('filter')]) }}',
                        progressUrl: '{{ route('admin.opnames.station.progress', $opname) }}',
                        counted: {{ $counted }},
                     })" class="space-y-4">
                    <div class="frappe-card p-3">
                        <form data-no-ajax @submit.prevent="jump()">
                            <div class="relative">
                                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-10 items-center justify-center text-ink-500">
                                    <x-icon name="search" class="h-[18px] w-[18px]" />
                                </span>
                                <input x-ref="scan" x-model="code" type="text" autocomplete="off" autocapitalize="off"
                                       spellcheck="false" placeholder="Scan barcode atau ketik SKU untuk melompat…"
                                       class="block h-11 w-full rounded-lg pl-10 pr-4 font-mono text-sm text-ink-950 placeholder:font-sans">
                            </div>
                        </form>
                        <p class="mt-2 h-4 text-[11px]" :class="message.type === 'error' ? 'text-red-600' : 'text-ink-500'"
                           x-text="message.text || 'Tidak ada di halaman ini? Pencariannya dilanjutkan ke seluruh sesi.'"></p>
                    </div>

                    {{--
                        Baris di bawah dirender server, jadi yang bisa dikabarkan
                        hanyalah bahwa isinya sudah berubah — memuat ulang sendiri
                        akan menghapus angka yang sedang diketik petugas.
                    --}}
                    <div x-cloak x-show="behind !== 0"
                         class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-orange-100 px-4 py-2.5 text-xs text-orange-800">
                        <span class="flex items-start gap-2">
                            <x-icon name="users" class="mt-px h-3.5 w-3.5 shrink-0" />
                            <span x-text="liveNote"></span>
                        </span>

                        <a href="{{ request()->fullUrl() }}" data-no-ajax
                           class="font-semibold text-amber-900 underline underline-offset-2">Muat ulang</a>
                    </div>

                    @if (request('search'))
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-ink-50 px-4 py-2.5 text-xs text-ink-600">
                            <span>Disaring untuk &ldquo;{{ request('search') }}&rdquo;</span>
                            <a href="{{ route('admin.opnames.show', ['opname' => $opname->id, 'filter' => request('filter')]) }}"
                               class="font-medium text-ink-950 underline underline-offset-2">Tampilkan semua</a>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('admin.opnames.count', $opname) }}"
                          @submit="pruneUntouched()">
                        @csrf

                        <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-3">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    {{-- "Berselisih" menunjukkan angka sistem tanpa
                                         menampilkannya, jadi ikut ditutup saat menghitung. --}}
                                    @foreach (array_filter([
                                        '' => 'Semua',
                                        'uncounted' => 'Belum dihitung',
                                        'variance' => $reveal ? 'Berselisih' : null,
                                    ]) as $value => $label)
                                        <a href="{{ route('admin.opnames.show', array_filter(['opname' => $opname->id, 'filter' => $value, 'search' => request('search')])) }}"
                                           @class([
                                               'inline-flex h-6 items-center rounded-full px-2.5 text-xs font-medium transition',
                                               'bg-ink-950 text-white' => request('filter', '') === $value,
                                               'bg-control text-ink-700 hover:bg-ink-200' => request('filter', '') !== $value,
                                           ])>{{ $label }}</a>
                                    @endforeach
                                </div>

                                @can('opnames.update')
                                    <button type="submit"
                                            class="btn btn-primary">
                                        <x-icon name="check" class="h-3.5 w-3.5" /> Simpan Hitungan
                                    </button>
                                @endcan
                            </div>

                            @if ($items->isEmpty())
                                <x-ui.empty-state icon="check-circle" title="Tidak ada baris pada saringan ini"
                                                  description="Ganti saringan di atas untuk melihat baris lainnya." />
                            @else
                                <ul class="divide-y divide-ink-50">
                                    @foreach ($items as $item)
                                        <li class="px-5 py-3.5 transition"
                                            data-sku="{{ strtoupper($item->product->sku) }}"
                                            data-barcode="{{ strtoupper($item->product->barcode ?? '') }}"
                                            :class="{
                                                'bg-amber-50': highlighted === {{ $item->id }},
                                                'bg-emerald-50': state[{{ $item->id }}]?.type === 'saved',
                                                'bg-red-50': state[{{ $item->id }}]?.type === 'error',
                                            }">
                                            {{--
                                                Di ponsel barisnya menumpuk: nama barang di atas,
                                                lalu selisih dan kolom hitung berdampingan dengan
                                                kolom yang cukup lebar untuk jempol.
                                            --}}
                                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
                                                <div class="min-w-0 flex-1">
                                                    <x-ui.sku :value="$item->product->sku" />
                                                    <p class="mt-1 truncate text-sm font-medium text-ink-950">{{ $item->product->name }}</p>
                                                    {{--
                                                        Yang disebut di sini hanya yang menolong petugas
                                                        menemukan barangnya — rak dan satuannya. Saldo
                                                        tercatat sengaja tidak ikut: angka yang terlihat
                                                        akan disalin, bukan dihitung.
                                                    --}}
                                                    <p class="text-[11px] text-ink-400">
                                                        @if ($item->product->location)
                                                            Rak {{ $item->product->location }} &middot;
                                                        @endif
                                                        satuan {{ $item->product->unit }}
                                                        @if ($item->counted_at)
                                                            &middot; dihitung {{ $item->counted_at->format('H:i') }}
                                                            @if ($item->counter) oleh {{ $item->counter->name }} @endif
                                                        @endif
                                                    </p>

                                                    {{-- Hasil simpan otomatis baris ini. --}}
                                                    <p x-cloak x-show="state[{{ $item->id }}]"
                                                       class="mt-1 text-[11px] font-medium"
                                                       :class="state[{{ $item->id }}]?.type === 'saved' ? 'text-emerald-600' : 'text-red-600'"
                                                       x-text="state[{{ $item->id }}]?.message"></p>
                                                </div>

                                                <div class="flex items-center gap-3">
                                                    @php $difference = $item->difference(); @endphp
                                                    <div class="w-20 shrink-0 text-right sm:w-24">
                                                        @if ($reveal)
                                                            <span @class([
                                                                'inline-flex rounded-lg px-2 py-1 text-sm font-semibold tabular-nums',
                                                                'bg-ink-50 text-ink-300' => ! $item->isCounted(),
                                                                'bg-ink-50 text-ink-500' => $item->isCounted() && $difference === 0,
                                                                'bg-emerald-50 text-emerald-700' => $difference > 0,
                                                                'bg-red-50 text-red-700' => $difference < 0,
                                                            ])>{{ $item->differenceLabel() }}</span>
                                                        @else
                                                            {{-- Keadaan barisnya, bukan selisihnya. --}}
                                                            <span @class([
                                                                'inline-flex rounded-lg px-2 py-1 text-[11px] font-medium',
                                                                'bg-ink-50 text-ink-400' => ! $item->isCounted(),
                                                                'bg-emerald-50 text-emerald-700' => $item->isCounted(),
                                                            ])>{{ $item->isCounted() ? 'Terhitung' : 'Belum' }}</span>
                                                        @endif
                                                    </div>

                                                    {{-- Nilai awal ikut dikirim agar baris yang sudah
                                                         dihitung rekan lain tidak tertimpa. --}}
                                                    <input type="hidden" name="baseline[{{ $item->id }}]"
                                                           value="{{ $item->counted_quantity }}">

                                                    <div class="flex flex-1 gap-2 sm:flex-none">
                                                        <div class="flex-1 sm:w-24 sm:flex-none">
                                                            <label class="mb-1 block text-center text-[11px] text-ink-400"
                                                                   for="count-{{ $item->id }}">Bagus</label>
                                                            <input id="count-{{ $item->id }}"
                                                                   type="number" min="0" max="999999" inputmode="numeric"
                                                                   name="counts[{{ $item->id }}]"
                                                                   value="{{ $item->counted_quantity }}"
                                                                   data-count-input="{{ $item->id }}"
                                                                   data-product="{{ $item->product_id }}"
                                                                   data-baseline="{{ $item->counted_quantity }}"
                                                                   placeholder="—"
                                                                   @change="autosave({{ $item->id }})"
                                                                   @disabled(! auth()->user()->can('opnames.update'))
                                                                   class="h-12 w-full rounded-lg text-center text-base font-semibold tabular-nums sm:h-11 sm:text-sm">
                                                        </div>

                                                        {{--
                                                            Rusak dicatat terpisah, bukan dikurangkan diam-diam
                                                            dari hitungan bagus. Selisih yang tidak dijelaskan
                                                            terbaca sebagai barang hilang — padahal hilang perlu
                                                            diselidiki, sedangkan rusak bisa diklaim ke pemasok.
                                                        --}}
                                                        <div class="flex-1 sm:w-24 sm:flex-none">
                                                            <label class="mb-1 block text-center text-[11px] text-red-400"
                                                                   for="damaged-{{ $item->id }}">Rusak</label>
                                                            <input id="damaged-{{ $item->id }}"
                                                                   type="number" min="0" max="999999" inputmode="numeric"
                                                                   name="damaged[{{ $item->id }}]"
                                                                   value="{{ $item->damaged_quantity ?: '' }}"
                                                                   data-damaged-input="{{ $item->id }}"
                                                                   data-baseline="{{ $item->damaged_quantity ?: '' }}"
                                                                   placeholder="0"
                                                                   @change="autosave({{ $item->id }})"
                                                                   @disabled(! auth()->user()->can('opnames.update'))
                                                                   class="h-12 w-full rounded-lg text-center text-base font-semibold tabular-nums text-red-700 placeholder:font-normal sm:h-11 sm:text-sm">
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            <x-ui.pagination :paginator="$items" />
                        </div>
                    </form>
                </div>
            @else
                {{-- Sesi terkunci: hasilnya dibaca, tidak diubah. --}}
                <x-ui.card title="Hasil Hitung" :subtitle="$counted.' dari '.$total.' SKU dihitung'" padding="p-0">
                    <div class="overflow-x-auto">
                        <table class="erp-table">
                            <thead>
                                <tr>
                                    <th><x-ui.sort key="product">Barang</x-ui.sort></th>
                                    <th class="text-right"><span class="inline-flex items-center gap-1"><x-ui.sort key="system" first="desc">Tercatat</x-ui.sort> <x-ui.hint text="Stok menurut sistem saat sesi dibuka." /></span></th>
                                    <th class="text-right"><span class="inline-flex items-center gap-1"><x-ui.sort key="counted" first="desc">Hitung</x-ui.sort> <x-ui.hint text="Hasil hitung fisik di rak." /></span></th>
                                    <th class="text-right"><span class="inline-flex items-center gap-1"><x-ui.sort key="difference">Selisih</x-ui.sort> <x-ui.hint text="Hitung dikurangi tercatat. Minus berarti barang kurang dari catatan." /></span></th>
                                    <th>Dihitung Oleh</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($items as $item)
                                    <tr>
                                        <td>
                                            <p class="text-sm font-medium text-ink-950">{{ $item->product->name }}</p>
                                            <div class="mt-1"><x-ui.sku :value="$item->product->sku" /></div>
                                        </td>
                                        <td class="text-right text-sm tabular-nums text-ink-500">{{ $item->system_quantity }}</td>
                                        <td class="text-right text-sm font-semibold tabular-nums text-ink-950">
                                            {{ $item->isCounted() ? $item->counted_quantity : '—' }}
                                        </td>
                                        <td class="text-right">
                                            <span @class([
                                                'text-sm font-semibold tabular-nums',
                                                'text-emerald-600' => $item->difference() > 0,
                                                'text-red-600' => $item->difference() < 0,
                                                'text-ink-400' => $item->difference() === 0,
                                            ])>{{ $item->differenceLabel() }}</span>

                                            @if ($item->wasAppliedDifferently())
                                                <p class="text-[11px] text-amber-600">dibukukan {{ $item->applied_difference }}</p>
                                            @endif

                                            {{-- Rusak disebut terpisah: ia bukan bagian dari selisih. --}}
                                            @if ($item->hasDamaged())
                                                <p class="text-[11px] font-medium text-red-600">{{ $item->damaged_quantity }} rusak</p>
                                            @endif
                                        </td>
                                        <td>
                                            <p class="text-xs text-ink-600">{{ $item->counter?->name ?? '—' }}</p>
                                            @if ($item->counted_at)
                                                <p class="text-[11px] text-ink-400">{{ $item->counted_at->translatedFormat('d M, H:i') }}</p>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <x-ui.pagination :paginator="$items" />
                </x-ui.card>
            @endif
        </div>

        <x-ui.card title="Status Sesi">
            <div class="space-y-5">
                @include('admin.partials.approval-status', ['document' => $opname])

                <dl class="space-y-3 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Cakupan</dt>
                        <dd class="text-right font-medium text-ink-950">{{ $opname->scopeLabel() }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Barang dipotret</dt>
                        <dd class="font-medium text-ink-950">{{ $total }} SKU</dd>
                    </div>
                    @if ($reveal)
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-ink-500">Berselisih</dt>
                            <dd class="font-medium text-ink-950">{{ $variance }} SKU</dd>
                        </div>
                    @endif
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Dibuka oleh</dt>
                        <dd class="font-medium text-ink-950">{{ $opname->user?->name ?? '—' }}</dd>
                    </div>
                </dl>

                {{--
                    Akurasi menjawab pertanyaan yang sebenarnya dicari dari
                    opname: seberapa bisa dipercaya catatan stok selama ini.
                --}}
                @if (! $reveal)
                    {{--
                        Yang menghitung tidak diberi tahu seberapa jauh
                        angkanya dari catatan: begitu diketahui, hitungan
                        berikutnya akan dicocokkan, bukan dihitung.
                    --}}
                    <p class="flex items-start gap-2 border-t border-ink-100 pt-4 text-[11px] leading-relaxed text-ink-500">
                        <x-icon name="lock" class="mt-px h-3.5 w-3.5 shrink-0" />
                        <span>
                            Saldo tercatat dan selisihnya disembunyikan selama sesi berjalan, supaya
                            hasil hitung benar-benar berasal dari rak. Angkanya terbuka setelah hasil
                            diajukan untuk disetujui.
                        </span>
                    </p>
                @endif

                @if ($reveal && $counted > 0)
                    <div class="border-t border-ink-100 pt-4">
                        <div class="flex items-baseline justify-between gap-3">
                            <p class="text-xs text-ink-400">Akurasi Catatan</p>
                            <p class="text-2xl font-semibold text-{{ $accuracyTone }}-600">
                                {{ $accuracy }}%
                            </p>
                        </div>

                        <div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-ink-100">
                            <div class="h-full rounded-full bg-{{ $accuracyTone }}-500"
                                 style="width: {{ $accuracy }}%"></div>
                        </div>

                        <p class="mt-1.5 text-[11px] leading-relaxed text-ink-400">
                            {{ $summary['matched'] }} dari {{ $counted }} SKU yang dihitung sudah sesuai catatan.
                        </p>

                        <dl class="mt-3 space-y-2 text-xs">
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-ink-500">Akurasi per unit</dt>
                                <dd class="font-semibold text-ink-950">{{ $opname->unitAccuracyPercentage() }}%</dd>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-ink-500">Tercatat vs ditemukan</dt>
                                <dd class="font-medium tabular-nums text-ink-950">
                                    {{ number_format($opname->countedSystemUnits(), 0, ',', '.') }}
                                    &rarr;
                                    {{ number_format($opname->countedUnits(), 0, ',', '.') }} unit
                                </dd>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-ink-500">Total meleset</dt>
                                <dd class="font-medium tabular-nums text-ink-950">{{ number_format($opname->absoluteVariance(), 0, ',', '.') }} unit</dd>
                            </div>
                        </dl>
                    </div>
                @endif

                @if ($opname->isEditable() && $total > $counted)
                    <p class="flex items-start gap-2 rounded-xl bg-amber-50 px-3 py-2.5 text-[11px] leading-relaxed text-amber-800 ring-1 ring-inset ring-amber-200">
                        <x-icon name="warning" class="mt-px h-3.5 w-3.5 shrink-0" />
                        <span>
                            {{ $total - $counted }} SKU belum dihitung. Barisnya dilewati saat hasil diterapkan —
                            stoknya dibiarkan apa adanya, bukan dianggap nol.
                        </span>
                    </p>
                @endif

                @if ($opname->note)
                    <p class="border-t border-ink-100 pt-4 text-xs leading-relaxed text-ink-500">{{ $opname->note }}</p>
                @endif
            </div>
        </x-ui.card>

        {{--
            Satu sesi boleh dikerjakan beberapa orang sekaligus; rekap ini
            yang membuat pembagian kerjanya terbaca tanpa membuka tiap baris.
        --}}
        @if ($contributors->isNotEmpty())
            <x-ui.card title="Petugas yang Menghitung"
                       :subtitle="$contributors->count().' orang mengerjakan sesi ini'"
                       class="lg:col-start-3">
                <ul class="divide-y divide-ink-50">
                    @foreach ($contributors as $contributor)
                        <li class="flex items-center gap-3 py-3 first:pt-0 last:pb-0">
                            <x-ui.avatar :name="$contributor['name']" size="sm" />

                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-ink-950">{{ $contributor['name'] }}</p>
                                <p class="text-[11px] text-ink-400">
                                    {{ $contributor['counted'] }} SKU dihitung
                                    &middot; {{ $contributor['variance'] }} berselisih
                                    @if ($contributor['last_at'])
                                        &middot; terakhir {{ \Illuminate\Support\Carbon::parse($contributor['last_at'])->format('H:i') }}
                                    @endif
                                </p>
                            </div>

                            <span class="shrink-0 rounded-lg bg-ink-50 px-2 py-1 text-xs font-semibold tabular-nums text-ink-700">
                                {{ $counted > 0 ? round($contributor['counted'] / $counted * 100) : 0 }}%
                            </span>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endif
    </div>
</x-app-layout>
