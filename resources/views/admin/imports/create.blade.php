<x-app-layout title="Import Berkas Resi">
    <x-ui.page-header title="Import Berkas Resi" subtitle="Unggah hasil ekspor pesanan TikTok Shop atau Shopee. Asal berkas dikenali otomatis."
                      :back="route('admin.imports.batches')" />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            {{-- Diunggah lewat AJAX (importUpload) tanpa memuat ulang halaman;
                 tanpa JavaScript, form tetap terkirim biasa. --}}
            <form method="POST" action="{{ route('admin.imports.store') }}" enctype="multipart/form-data" data-no-ajax
                  x-data="importUpload({ maxMb: 20 })" @submit.prevent="submit()">
                @csrf

                <x-ui.card title="Berkas Ekspor TikTok Shop / Shopee" subtitle="Unggah langsung berkas Excel (.xlsx / .xls) hasil ekspor — CSV juga diterima. Maksimal 20 MB.">
                    <label class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed px-6 py-12 text-center transition"
                           :class="busy ? 'cursor-wait border-ink-200 opacity-60' : (drag ? 'cursor-pointer border-ink-950 bg-ink-50' : 'cursor-pointer border-ink-200 hover:border-ink-300 hover:bg-ink-50/50')"
                           @dragover.prevent="drag = ! busy" @dragleave.prevent="drag = false"
                           @drop.prevent="drop($event)">
                        <input type="file" name="file" accept=".xlsx,.xls,.csv,.txt" class="sr-only" required x-ref="file"
                               :disabled="busy" @change="pick($event.target.files)">

                        <span class="inline-flex h-12 w-12 items-center justify-center rounded-lg bg-control text-ink-700">
                            <x-icon name="document" class="h-6 w-6" />
                        </span>

                        <span class="mt-4 block text-sm font-semibold text-ink-950" x-show="! name">
                            Klik untuk memilih berkas Excel
                        </span>
                        <span class="mt-4 block break-all font-mono text-sm font-semibold text-ink-950" x-show="name" x-cloak x-text="name"></span>

                        <span class="mt-1 block text-xs text-ink-500" x-show="! name">
                            atau tarik berkasnya ke sini &middot; .xlsx, .xls, .csv
                        </span>
                        <span class="mt-1 block text-xs text-emerald-600" x-show="name && ! busy" x-cloak>
                            Berkas siap diimport
                        </span>
                    </label>

                    {{-- Indikator proses: unggah (persen) lalu baca & cocokkan isi berkas. --}}
                    <div x-show="busy" x-cloak class="mt-4 rounded-xl border border-ink-100 bg-ink-50/60 p-4" role="status" aria-live="polite">
                        <div class="flex items-center gap-3">
                            <span class="h-4 w-4 shrink-0 animate-spin rounded-full border-2 border-ink-950 border-t-transparent"></span>
                            <p class="text-sm font-semibold text-ink-950"
                               x-text="phase === 'upload' ? `Mengunggah berkas… ${percent}%` : 'Memproses berkas — membaca resi dan mencocokkan SKU…'"></p>
                        </div>
                        <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-ink-100">
                            <div class="h-full rounded-full bg-ink-950 transition-all duration-200"
                                 :class="phase === 'process' && 'animate-pulse'"
                                 :style="`width: ${phase === 'upload' ? percent : 100}%`"></div>
                        </div>
                        <p class="mt-2 text-xs text-ink-500">Berkas besar bisa memakan waktu beberapa menit. Jangan tutup atau pindah halaman sampai selesai.</p>
                    </div>

                    <p x-show="error" x-cloak x-text="error" class="mt-3 text-sm text-red-600"></p>
                    <x-input-error :messages="$errors->get('file')" class="mt-3" />

                    <div class="mt-5 flex flex-col gap-2 sm:flex-row">
                        <x-ui.button type="submit" icon="check" class="flex-1"
                                     x-bind:disabled="busy" x-bind:data-busy="busy ? 'true' : null">
                            <span x-text="busy ? 'Sedang Memproses…' : 'Proses Berkas'">Proses Berkas</span>
                        </x-ui.button>
                        <x-ui.button :href="route('admin.imports.batches')" variant="secondary" class="flex-1"
                                     x-bind:class="busy && 'pointer-events-none opacity-50'" x-bind:aria-disabled="busy">Batal</x-ui.button>
                    </div>
                </x-ui.card>
            </form>
        </div>

        <div class="space-y-6">
            @foreach ([
                'TikTok Shop' => [
                    'hint' => 'Pesanan > Kelola Pesanan > Ekspor.',
                    'columns' => [
                        ['Tracking ID', 'Wajib. Nomor resi, kunci pencocokan saat scan.', true],
                        ['Seller SKU', 'Wajib. Kunci ke master barang; bila kosong dipakai Variation.', true],
                        ['Quantity', 'Kuantitas per baris SKU.', false],
                        ['Order ID', 'Ditampilkan sebagai referensi.', false],
                        ['Product Name, Variation', 'Cadangan bila SKU belum terdaftar.', false],
                        ['Normal or Pre-order, Created Time, Paid Time', 'Dasar batas kirim: waktu bayar + lama PO barangnya (atau aturan Normal).', false],
                        ['Delivery Option', 'Instan / besok sampai ditandai prioritas.', false],
                        ['Order Status, Shipping Provider Name, Buyer Message', 'Informasi pelengkap.', false],
                    ],
                ],
                'Shopee' => [
                    'hint' => 'Seller Centre > Pesanan Saya > Export. Bahasa Indonesia atau Inggris.',
                    'columns' => [
                        ['No. Resi', 'Wajib. Nomor resi, kunci pencocokan saat scan.', true],
                        ['Nomor Referensi SKU', 'Wajib. Kunci ke master barang; bila kosong dipakai SKU Induk.', true],
                        ['Jumlah', 'Kuantitas per baris SKU.', false],
                        ['No. Pesanan', 'Ditampilkan sebagai referensi.', false],
                        ['Nama Produk, Nama Variasi', 'Cadangan bila SKU belum terdaftar.', false],
                        ['Pesanan Harus Dikirimkan Sebelum', 'Batas kirim dari Shopee, dipakai apa adanya.', false],
                        ['Opsi Pengiriman', 'Ekspedisi; Instant / Same Day ditandai prioritas.', false],
                        ['Status Pesanan, Total Harga Produk, Catatan dari Pembeli', 'Status Batal ikut membatalkan resi. Harga untuk laporan omzet.', false],
                    ],
                ],
            ] as $source => $spec)
                <x-ui.card :title="'Kolom yang Dibaca: '.$source" :subtitle="$spec['hint'].' Hanya kolom ini yang disimpan; data pembeli dan alamat tidak ikut masuk.'">
                    <ul class="space-y-2.5 text-sm">
                        @foreach ($spec['columns'] as [$column, $desc, $required])
                            <li class="flex items-start gap-2.5">
                                <x-icon :name="$required ? 'check-circle' : 'circle'"
                                        class="mt-0.5 h-4 w-4 shrink-0 {{ $required ? 'text-ink-950' : 'text-ink-300' }}" />
                                <span class="min-w-0">
                                    <span class="block text-xs font-semibold text-ink-950">
                                        {{ $column }}
                                        @if ($required)
                                            <span class="ml-1 rounded bg-red-100 px-1 py-px text-[11px] font-medium text-red-700">wajib</span>
                                        @endif
                                    </span>
                                    <span class="block text-xs text-ink-500">{{ $desc }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endforeach

            <div class="rounded-2xl border border-ink-100 bg-ink-50/60 p-5">
                <p class="flex items-center gap-2 text-xs text-ink-400">
                    <x-icon name="info" class="h-3.5 w-3.5" /> Cara kerja
                </p>
                <ul class="mt-3 space-y-2 text-xs leading-relaxed text-ink-600">
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">1.</span> Berkas Excel dibaca langsung — tidak perlu diubah ke CSV lebih dulu. Asal berkas (TikTok Shop atau Shopee) dikenali dari judul kolomnya.</li>
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">2.</span> Baris keterangan kolom dari TikTok otomatis dilewati.</li>
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">3.</span> Beberapa baris dengan nomor resi sama digabung menjadi satu pesanan.</li>
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">4.</span> Setiap SKU dicocokkan ke master barang. SKU yang belum ada ditandai.</li>
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">5.</span> Resi yang sudah ada di sistem dilewati tanpa mengubah datanya, jadi berkas boleh diunggah beberapa kali sehari meski bertumpuk. Resi yang dipakai beberapa pesanan, atau pesanan yang sudah punya resi lain, dicegat sebagai gagal.</li>
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">6.</span> Baris yang gagal (mis. resi kosong karena belum Atur Pengiriman) bisa diunduh beserta alasannya dari halaman detail import.</li>
                    <li class="flex gap-2"><span class="font-semibold text-ink-950">7.</span> Saat scan resi, sistem mengambil daftar barang dari data ini.</li>
                </ul>
            </div>
        </div>
    </div>
</x-app-layout>
