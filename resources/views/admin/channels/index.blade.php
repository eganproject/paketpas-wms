<x-app-layout title="Toko Marketplace">
    <x-ui.page-header title="Toko Marketplace" icon="store"
                      subtitle="Toko Shopee/TikTok Shop yang terhubung ke akun ini, beserta pengaturan sinkronnya.">
        @can('channels.connect')
            <x-slot:actions>
                <x-ui.button :href="route('admin.channels.shopee.connect')" icon="plus" data-connect="shopee">Hubungkan toko Shopee</x-ui.button>
                <x-ui.button :href="route('admin.channels.tiktok_shop.connect')" icon="plus" variant="secondary" data-connect="tiktok_shop">Hubungkan toko TikTok Shop</x-ui.button>
            </x-slot:actions>
        @endcan
    </x-ui.page-header>

    @if (session('channel_error'))
        <div class="mb-5 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800" role="alert" data-connect-error>
            <p class="font-semibold">Toko belum terhubung</p>
            <p class="mt-1 text-xs leading-5">{{ session('channel_error') }}</p>
        </div>
    @endif

    @can('channels.connect')
        @php
            $titles = ['shopee' => 'Shopee', 'tiktok_shop' => 'TikTok Shop'];
            $notReady = array_filter($missingCredentials);
        @endphp
        @if ($notReady !== [])
            <div class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-credentials-missing>
                @foreach ($notReady as $channel => $missing)
                    <p @class(['mt-2' => ! $loop->first])>
                        <span class="font-semibold">Hubungkan toko {{ $titles[$channel] }} belum bisa dipakai.</span>
                        @can('platform.marketplace')
                            Kunci aplikasi yang belum diisi: {{ implode(', ', $missing) }}.
                            <a href="{{ route('admin.platform.marketplace-credentials.index') }}" class="font-semibold underline">Isi di Kunci Marketplace</a>.
                        @else
                            Admin Paketpas belum mengisi kunci aplikasi {{ $titles[$channel] }}. Hubungi admin Paketpas.
                        @endcan
                    </p>
                @endforeach
            </div>
        @endif
    @endcan

    @unless ($syncEnabled)
        <div class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-sync-disabled>
            <p class="font-semibold">Sinkron otomatis belum dinyalakan di server</p>
            <p class="mt-1 text-xs leading-5 text-amber-800">
                Pengaturan di bawah tersimpan, tetapi pesanan, stok, dan retur baru berjalan setelah
                sinkron dinyalakan oleh admin Paketpas.
                @if (auth()->user()->is_platform_admin)
                    (Server: CHANNEL_SYNC_ENABLED, lihat DEPLOY.md bagian 11.)
                @endif
            </p>
        </div>
    @endunless

    @if ($accounts->isEmpty())
        <div class="rounded-2xl border border-ink-100 bg-white">
            <x-ui.empty-state icon="store" title="Belum ada toko yang terhubung"
                              description="Hubungkan toko Shopee atau TikTok Shop untuk mulai menarik pesanan dan mengirim stok dari Paketpas." />
        </div>
    @else
        <div class="grid gap-4 xl:grid-cols-2">
            @foreach ($accounts as $account)
                @php
                    $runs = ($lastRuns[$account->id] ?? collect())->keyBy('operation');
                    $unmapped = $account->listings_count - $account->mapped_count;
                @endphp
                <div class="rounded-2xl border border-ink-100 bg-white p-5" data-account="{{ $account->id }}">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <x-ui.marketplace-mark :marketplace="$account->channel" />
                                <h2 class="truncate text-sm font-semibold text-ink-950">{{ $account->name }}</h2>
                            </div>
                            <p class="mt-1 text-xs text-ink-500">
                                ID toko <span class="font-mono">{{ $account->external_shop_id }}</span>
                                @if ($account->region) · {{ $account->region }} @endif
                                @if ($account->environment !== 'live') · <span class="text-amber-700">{{ \App\Support\ChannelLabels::environment($account->environment) }}</span> @endif
                            </p>
                        </div>
                        @php
                            [$label, $variant] = match (true) {
                                ! $account->is_active => ['Nonaktif', 'neutral'],
                                $account->status === \App\Models\ChannelAccount::STATUS_EXPIRED => ['Perlu dihubungkan ulang', 'danger'],
                                $account->status === \App\Models\ChannelAccount::STATUS_DISCONNECTED => ['Terputus', 'danger'],
                                $account->isThrottled() => ['Istirahat sementara', 'warning'],
                                default => ['Terhubung', 'success'],
                            };
                        @endphp
                        <x-ui.badge :variant="$variant">{{ $label }}</x-ui.badge>
                    </div>

                    <dl class="mt-4 grid grid-cols-3 gap-3 text-xs">
                        <div>
                            <dt class="text-ink-500">Listing</dt>
                            <dd class="mt-0.5 text-base font-semibold text-ink-950">{{ number_format($account->listings_count) }}</dd>
                        </div>
                        <div>
                            <dt class="text-ink-500">Belum dipetakan</dt>
                            <dd class="mt-0.5 text-base font-semibold {{ $unmapped > 0 ? 'text-amber-700' : 'text-ink-950' }}">
                                <a href="{{ route('admin.channels.listings.index', ['account' => $account->id, 'status' => 'unmapped']) }}" class="hover:underline">{{ number_format($unmapped) }}</a>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-ink-500">Retur perlu pemetaan</dt>
                            <dd class="mt-0.5 text-base font-semibold {{ $account->pending_returns_count > 0 ? 'text-amber-700' : 'text-ink-950' }}">
                                <a href="{{ route('admin.channels.returns.index', ['account' => $account->id, 'link' => 'needs_mapping']) }}" class="hover:underline">{{ number_format($account->pending_returns_count) }}</a>
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-4 space-y-1 text-xs text-ink-500">
                        <p>Token berlaku sampai: {{ $account->access_token_expires_at?->format('d M Y H:i') ?? '—' }}</p>
                        <p>Pesanan terakhir ditarik: {{ $account->last_order_poll_at?->diffForHumans() ?? 'belum pernah' }}
                            · Webhook terakhir: {{ $account->last_webhook_at?->diffForHumans() ?? 'belum ada' }}</p>
                        <p>Stok terakhir dikirim: {{ $account->last_stock_push_at?->diffForHumans() ?? 'belum pernah' }}</p>
                        @foreach (['orders_pull' => 'Pesanan', 'stock_push' => 'Stok', 'listings_pull' => 'Katalog', 'returns_pull' => 'Retur'] as $operation => $name)
                            @if ($run = $runs->get($operation))
                                <p>{{ $name }}: <span @class(['text-rose-700' => $run->status === 'failed', 'text-amber-700' => in_array($run->status, ['throttled', 'partial'], true)])>{{ \App\Support\ChannelLabels::status($run->status) }}</span>
                                    {{ $run->started_at?->diffForHumans() }}</p>
                            @endif
                        @endforeach
                    </div>

                    @if ($account->last_error)
                        <p class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-700" data-last-error>{{ $account->last_error }}</p>
                    @endif

                    @can('channels.update')
                        <form method="POST" action="{{ route('admin.channels.update', $account) }}" class="mt-4 space-y-3 border-t border-ink-100 pt-4">
                            @csrf
                            @method('PUT')
                            <x-ui.toggle name="is_active" :checked="$account->is_active" label="Toko aktif"
                                         description="Matikan untuk menghentikan semua sinkron toko ini sementara." />
                            <x-ui.toggle name="order_sync_enabled" :checked="$account->order_sync_enabled" label="Tarik pesanan & retur"
                                         description="Pesanan baru dipakai untuk menahan stok dan menghitung laba; retur dibuatkan dokumen draf. Daftar Pesanan dan packing masih dari Import Resi." />
                            <x-ui.toggle name="stock_push_enabled" :checked="$account->stock_push_enabled" label="Kirim stok ke toko"
                                         description="Stok listing yang sudah dipetakan dikirim ke toko. Hanya satu aplikasi yang boleh mengirim stok ke satu toko." />
                            @unless ($account->stock_push_enabled)
                                <label class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                    <input type="checkbox" name="confirm_single_writer" value="1"
                                           class="mt-0.5 rounded border-ink-300 text-ink-950 focus:ring-ink-950">
                                    <span>Saya sudah mematikan kirim stok dari aplikasi lain (mis. Optima) untuk toko ini.
                                        Wajib dicentang saat menyalakan kirim stok.</span>
                                </label>
                            @endunless
                            <x-input-error :messages="$errors->get('confirm_single_writer')" />
                            <x-input-error :messages="$errors->get('stock_push_enabled')" />
                            <div class="flex justify-end">
                                <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan pengaturan</x-ui.button>
                            </div>
                        </form>
                    @endcan
                </div>
            @endforeach
        </div>
    @endif
</x-app-layout>
