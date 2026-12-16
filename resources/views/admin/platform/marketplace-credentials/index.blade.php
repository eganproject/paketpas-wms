@php
    use App\Platform\MarketplaceCredentials;
    $titles = ['shopee' => 'Shopee Open Platform', 'tiktok_shop' => 'TikTok Shop Partner Center'];
    $consoles = [
        'shopee' => 'Daftarkan di console Shopee Open Platform (App › Redirect URL Domain dan Push Mechanism › Live Push URL).',
        'tiktok_shop' => 'Daftarkan di TikTok Shop Partner Center (App & Service › Redirect URL dan Webhook).',
    ];
@endphp

<x-app-layout title="Kunci Marketplace">
    <x-ui.page-header title="Kunci Marketplace" icon="key"
                      subtitle="Khusus admin platform. Kunci app partner Shopee & TikTok Shop dipakai semua klien untuk menghubungkan tokonya. Rahasia disimpan terenkripsi dan tidak pernah ditampilkan ulang." />

    <div class="mb-5 rounded-2xl border border-ink-100 bg-white p-4 text-xs leading-5 text-ink-600">
        Nilai yang diisi di sini mengalahkan .env server. Kolom kunci rahasia yang dibiarkan kosong berarti tidak diubah;
        centang <span class="font-semibold">Kosongkan</span> untuk menghapusnya, lalu nilai di .env (bila ada) dipakai lagi.
        Kunci tersimpan terkunci dengan APP_KEY server: jangan ganti APP_KEY, atau kunci harus diisi ulang.
    </div>

    <div class="grid gap-5 xl:grid-cols-2">
        @foreach ($fields as $channel => $channelFields)
            <form method="POST" action="{{ route('admin.platform.marketplace-credentials.update', $channel) }}"
                  class="rounded-2xl border border-ink-100 bg-white p-5" data-credentials="{{ $channel }}" autocomplete="off">
                @csrf
                @method('PUT')

                <div class="mb-4 flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <x-ui.marketplace-mark :marketplace="$channel" />
                        <h2 class="text-sm font-semibold text-ink-950">{{ $titles[$channel] }}</h2>
                    </div>
                    @if ($missing[$channel] === [])
                        <x-ui.badge variant="success">Lengkap</x-ui.badge>
                    @else
                        <x-ui.badge variant="warning">Belum lengkap</x-ui.badge>
                    @endif
                </div>

                @if ($missing[$channel] !== [])
                    <p class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900" data-missing>
                        Tombol hubungkan toko belum bisa dipakai klien. Yang belum diisi: {{ implode(', ', $missing[$channel]) }}.
                    </p>
                @endif

                <div class="space-y-4">
                    @foreach ($channelFields as $key => $field)
                        @php
                            $change = $updated->get($key);
                            $status = match ($field['source']) {
                                MarketplaceCredentials::SOURCE_DATABASE => 'Sudah diisi di halaman ini',
                                MarketplaceCredentials::SOURCE_ENV => 'Memakai nilai dari .env server',
                                default => $field['required'] ? 'Belum diisi (wajib)' : 'Belum diisi (opsional)',
                            };
                        @endphp
                        <x-ui.field :label="$field['label']" :for="$field['name']" :error="$errors->get($field['name'])">
                            @if ($key === 'shopee.environment')
                                <x-ui.select :id="$field['name']" :name="$field['name']">
                                    <option value="">Ikuti .env ({{ $field['env_value'] ?: 'live' }})</option>
                                    <option value="live" @selected(old($field['name'], $field['value']) === 'live')>Live (toko asli)</option>
                                    <option value="sandbox" @selected(old($field['name'], $field['value']) === 'sandbox')>Sandbox (uji coba)</option>
                                </x-ui.select>
                            @elseif ($field['secret'])
                                <x-ui.password-input :id="$field['name']" :name="$field['name']" autocomplete="new-password"
                                                     :placeholder="$field['source'] ? 'Sudah diisi. Ketik untuk mengganti.' : 'Belum diisi'" />
                            @else
                                <x-text-input :id="$field['name']" :name="$field['name']" :value="old($field['name'], $field['value'])"
                                              :placeholder="$field['env_value'] !== '' ? 'Dari .env: '.$field['env_value'] : 'Belum diisi'" />
                            @endif
                            <div class="mt-1 flex flex-wrap items-center justify-between gap-2 text-xs">
                                <span @class(['text-ink-500', 'text-amber-700' => $field['source'] === null && $field['required']]) data-status="{{ $key }}">
                                    {{ $status }}@if ($change && $field['source'] === MarketplaceCredentials::SOURCE_DATABASE)
                                        · diubah {{ $change->created_at?->format('d M Y H:i') }} oleh {{ $change->user?->name ?? 'sistem' }}@endif
                                </span>
                                @if ($field['secret'] && $field['source'] === MarketplaceCredentials::SOURCE_DATABASE)
                                    <label class="flex items-center gap-1.5 text-ink-600">
                                        <x-ui.checkbox name="clear[{{ $field['name'] }}]" value="1" /> Kosongkan
                                    </label>
                                @endif
                            </div>
                        </x-ui.field>
                    @endforeach
                </div>

                <div class="mt-5 rounded-xl bg-ink-50 p-3 text-xs">
                    <p class="mb-2 text-ink-600">{{ $consoles[$channel] }}</p>
                    <dl class="space-y-1.5">
                        @foreach ($urls[$channel] as $label => $url)
                            <div>
                                <dt class="text-ink-500">{{ $label }}</dt>
                                <dd class="break-all font-mono text-ink-900" data-url>{{ $url }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>

                <div class="mt-4 flex justify-end"><x-ui.button type="submit" icon="check">Simpan kunci</x-ui.button></div>
            </form>
        @endforeach
    </div>

    <div class="mt-5 rounded-2xl border border-ink-100 bg-white p-5">
        <p class="mb-3 text-sm font-semibold text-ink-950">Riwayat perubahan</p>
        @forelse ($changes as $change)
            <p class="text-xs text-ink-600" data-change>
                {{ $change->created_at?->format('d M Y H:i') }} ·
                {{ MarketplaceCredentials::FIELDS[$change->key]['label'] ?? $change->key }}
                ({{ str_starts_with($change->key, 'shopee.') ? 'Shopee' : 'TikTok Shop' }})
                {{ $change->action === 'cleared' ? 'dikosongkan' : 'diisi' }} oleh {{ $change->user?->name ?? 'sistem' }}
            </p>
        @empty
            <p class="text-xs text-ink-400">Belum ada perubahan dari halaman ini.</p>
        @endforelse
    </div>
</x-app-layout>
