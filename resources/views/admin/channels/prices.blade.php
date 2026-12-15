@php
    use App\Channels\Pricing\PriceQuote;
    use App\Support\Money;

    $ruleScopes = [];
    if ($account) {
        $ruleScopes = [
            ['scope' => 'default', 'title' => 'Bawaan semua toko', 'rule' => $defaultRule,
             'hint' => 'Dipakai bila channel dan toko tidak punya aturan sendiri.'],
            ['scope' => 'channel:'.$account->channel, 'title' => 'Semua toko '.($account->channel === 'tiktok_shop' ? 'TikTok Shop' : ucfirst($account->channel)), 'rule' => $channelRule,
             'hint' => 'Mengalahkan aturan bawaan untuk channel ini.'],
            ['scope' => 'account:'.$account->id, 'title' => 'Khusus '.$account->name, 'rule' => $accountRule,
             'hint' => 'Paling khusus: mengalahkan aturan channel dan bawaan.'],
        ];
    }
    $sourceLabel = fn (PriceQuote $q) => match (true) {
        $q->source === PriceQuote::SOURCE_OVERRIDE => 'harga tetap',
        $q->ruleScope === 'default' => 'aturan bawaan',
        str_starts_with((string) $q->ruleScope, 'channel:') => 'aturan channel',
        str_starts_with((string) $q->ruleScope, 'account:') => 'aturan toko',
        default => 'harga dasar',
    };
@endphp

<x-app-layout title="Harga Marketplace">
    <x-ui.page-header title="Harga per Toko" icon="trending-up"
                      subtitle="Harga dasar per SKU, aturan markup per channel/toko, dan harga yang akan dikirim. Harga di bawah HPP + margin minimum tidak pernah dikirim." />

    @if ($accounts->isEmpty())
        <div class="rounded-2xl border border-ink-100 bg-white">
            <x-ui.empty-state icon="store" title="Belum ada toko yang terhubung"
                              description="Hubungkan toko Shopee atau TikTok Shop dulu, lalu petakan listingnya ke SKU internal." />
        </div>
    @else
        <form method="GET" action="{{ route('admin.channels.prices.index') }}" data-auto-submit
              class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 sm:flex-row sm:items-center">
            <x-ui.select name="account" class="sm:w-60">
                @foreach ($accounts as $option)
                    <option value="{{ $option->id }}" @selected($account?->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </x-ui.select>
            <div class="relative flex-1">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                    <x-icon name="search" class="h-4 w-4" />
                </span>
                <x-text-input type="search" name="search" :value="request('search')" placeholder="Cari SKU atau nama barang..." class="pl-8" />
            </div>
            <x-ui.select name="filter" class="sm:w-48">
                <option value="">Semua SKU terpetakan</option>
                <option value="send" @selected(request('filter') === 'send')>Akan dikirim</option>
                <option value="held" @selected(request('filter') === 'held')>Ditahan</option>
                <option value="unpriced" @selected(request('filter') === 'unpriced')>Tanpa harga dasar</option>
            </x-ui.select>
            <x-ui.button type="submit" variant="secondary" icon="filter">Terapkan</x-ui.button>
        </form>

        @unless ($syncEnabled)
            <div class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-sync-disabled>
                <p class="font-semibold">Sinkron otomatis belum dinyalakan di server</p>
                <p class="mt-1 text-xs leading-5 text-amber-800">Harga tersimpan dan pratinjau di bawah tetap benar, tetapi tidak ada harga yang dikirim sampai sinkron dinyalakan oleh admin Paketpas.@if (auth()->user()->is_platform_admin) (Server: CHANNEL_SYNC_ENABLED.)@endif</p>
            </div>
        @endunless

        <div class="mb-5 grid gap-3 sm:grid-cols-4">
            <x-ui.stat-card label="SKU terpetakan" :value="number_format($stats['products'])" icon="tag" />
            <x-ui.stat-card label="Akan dikirim" :value="number_format($stats['send'])" icon="upload"
                            :href="route('admin.channels.prices.index', ['account' => $account->id, 'filter' => 'send'])" />
            <x-ui.stat-card label="Ditahan (batas bawah/HPP)" :value="number_format($stats['held'])" icon="warning"
                            :href="route('admin.channels.prices.index', ['account' => $account->id, 'filter' => 'held'])" />
            <x-ui.stat-card label="Tanpa harga dasar" :value="number_format($stats['unpriced'])" icon="info"
                            :href="route('admin.channels.prices.index', ['account' => $account->id, 'filter' => 'unpriced'])" />
        </div>

        <div class="mb-5 grid gap-4 xl:grid-cols-4">
            {{-- Saklar kirim harga --}}
            <div class="rounded-2xl border border-ink-100 bg-white p-5" data-price-push>
                <h2 class="text-sm font-semibold text-ink-950">Kirim harga ke {{ $account->name }}</h2>
                <p class="mt-1 text-xs text-ink-500">
                    @if (! $supportsPush)
                        Marketplace toko ini belum mendukung kirim harga.
                    @elseif ($account->price_push_enabled)
                        Menyala. Terakhir dikirim: {{ $account->last_price_push_at?->diffForHumans() ?? 'belum pernah' }}.
                    @else
                        Mati. Harga hanya dihitung dan dipratinjau, tidak dikirim.
                    @endif
                </p>
                @if ($supportsPush && $canUpdate)
                    @can('channels.update')
                        <form method="POST" action="{{ route('admin.channels.prices.push', $account) }}" class="mt-4 space-y-3">
                            @csrf
                            @method('PUT')
                            <x-ui.toggle name="price_push_enabled" :checked="$account->price_push_enabled" label="Kirim harga yang berubah"
                                         description="Hanya listing yang harganya berubah, per batch, dengan batas panggilan." />
                            @unless ($account->price_push_enabled)
                                <label class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                    <input type="checkbox" name="confirm_price_push" value="1" class="mt-0.5 rounded border-ink-300 text-ink-950 focus:ring-ink-950">
                                    <span>Harga di toko boleh diganti harga dari Paketpas, dan aplikasi lain sudah berhenti mengubah harga toko ini.</span>
                                </label>
                            @endunless
                            <x-input-error :messages="$errors->get('confirm_price_push')" />
                            <x-input-error :messages="$errors->get('price_push_enabled')" />
                            <div class="flex justify-end">
                                <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan Aturan</x-ui.button>
                            </div>
                        </form>
                    @endcan
                @endif
            </div>

            {{-- Aturan per tingkat --}}
            @foreach ($ruleScopes as $scope)
                @php $rule = $scope['rule']; @endphp
                <div class="rounded-2xl border border-ink-100 bg-white p-5" data-rule="{{ $scope['scope'] }}">
                    <div class="flex items-start justify-between gap-2">
                        <h2 class="text-sm font-semibold text-ink-950">{{ $scope['title'] }}</h2>
                        @if ($rule)
                            <x-ui.badge variant="success">Aktif</x-ui.badge>
                        @else
                            <x-ui.badge>Belum ada</x-ui.badge>
                        @endif
                    </div>
                    <p class="mt-1 text-xs text-ink-500">{{ $scope['hint'] }}</p>
                    @if ($canUpdate)
                        <form method="POST" action="{{ route('admin.channels.prices.rules.update') }}" class="mt-3 grid grid-cols-2 gap-2 text-xs">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="scope" value="{{ $scope['scope'] }}">
                            <input type="hidden" name="account" value="{{ $account->id }}">
                            <label>Markup %
                                <x-text-input name="markup_percent" type="number" step="0.01" :value="$rule ? (float) $rule->markup_percent : 0" class="mt-0.5" />
                            </label>
                            <label>Markup nominal
                                <x-text-input name="markup_amount" type="number" step="1" :value="$rule ? (float) $rule->markup_amount : 0" class="mt-0.5" />
                            </label>
                            <label>Kelipatan bulat
                                <x-text-input name="rounding_step" type="number" min="0" step="1" :value="$rule?->rounding_step ?? 0" class="mt-0.5" />
                            </label>
                            <label>Arah bulat
                                <x-ui.select name="rounding_mode" class="mt-0.5">
                                    <option value="up" @selected(($rule?->rounding_mode ?? 'up') === 'up')>Ke atas</option>
                                    <option value="nearest" @selected($rule?->rounding_mode === 'nearest')>Terdekat</option>
                                    <option value="down" @selected($rule?->rounding_mode === 'down')>Ke bawah</option>
                                </x-ui.select>
                            </label>
                            <label class="col-span-2">Margin minimum di atas HPP (%)
                                <x-text-input name="min_margin_percent" type="number" min="0" step="0.01"
                                              :value="$rule?->min_margin_percent !== null ? (float) $rule->min_margin_percent : ''"
                                              placeholder="kosong = ikut tingkat di atas" class="mt-0.5" />
                            </label>
                            <div class="col-span-2 flex justify-end gap-1">
                                <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan Aturan</x-ui.button>
                            </div>
                        </form>
                        @if ($rule)
                            <form method="POST" action="{{ route('admin.channels.prices.rules.destroy') }}" class="mt-1 flex justify-end"
                                  data-confirm="Hapus aturan harga ini?"
                                  data-confirm-text="Harga untuk tingkat ini kembali mengikuti aturan di atasnya."
                                  data-confirm-button="Ya, hapus" data-confirm-variant="danger">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="scope" value="{{ $scope['scope'] }}">
                                <input type="hidden" name="account" value="{{ $account->id }}">
                                <x-ui.button type="submit" variant="ghost" size="sm">Hapus aturan</x-ui.button>
                            </form>
                        @endif
                    @elseif ($rule)
                        <p class="mt-3 text-xs text-ink-700">Markup {{ (float) $rule->markup_percent }}% + {{ Money::format($rule->markup_amount) }},
                            bulat {{ $rule->rounding_step ?: 'tanpa' }}{{ $rule->rounding_step ? ' ('.$rule->rounding_mode.')' : '' }}.</p>
                    @endif
                </div>
            @endforeach
        </div>

        <x-input-error :messages="$errors->get('base.*')" class="mb-3" />
        <x-input-error :messages="$errors->get('override.*')" class="mb-3" />
        <x-input-error :messages="array_merge($errors->get('markup_percent'), $errors->get('markup_amount'), $errors->get('rounding_step'), $errors->get('min_margin_percent'), $errors->get('scope'))" class="mb-3" />

        <div class="mb-5 overflow-hidden rounded-2xl border border-ink-100 bg-white">
            @if (! $products || $products->isEmpty())
                <x-ui.empty-state icon="tag" title="Tidak ada SKU"
                                  description="Hanya SKU yang sudah dipetakan ke listing toko ini yang tampil. Ubah filter bila sedang menyaring." />
            @else
                @if ($canUpdate)
                    <div class="flex flex-wrap items-center justify-end gap-2 border-b border-ink-100 p-3">
                        <form id="base-form" method="POST" action="{{ route('admin.channels.prices.base') }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="account" value="{{ $account->id }}">
                            <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan harga dasar</x-ui.button>
                        </form>
                        <form id="override-form" method="POST" action="{{ route('admin.channels.prices.overrides', $account) }}">
                            @csrf
                            @method('PUT')
                            <x-ui.button type="submit" variant="secondary" size="sm" icon="check">Simpan harga tetap toko</x-ui.button>
                        </form>
                    </div>
                @endif
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                @if ($canViewCost)<th class="text-right" data-cost-column>HPP</th>@endif
                                <th class="text-right">Harga dasar</th>
                                <th class="text-right">Harga tetap toko</th>
                                <th class="text-right">Harga toko</th>
                                @if ($canViewCost)<th class="text-right" data-cost-column>Batas bawah</th>@endif
                                <th class="text-right">Di marketplace</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($products as $product)
                                @php
                                    $quote = $quotes[$product->id] ?? null;
                                    $productListings = $listingsByProduct[$product->id] ?? collect();
                                    $pending = $quote && $quote->sendable() && $productListings->contains(fn ($l) => \App\Jobs\Channels\PushChannelPrices::changed($l->price_pushed, $quote->price));
                                @endphp
                                <tr class="align-top" data-product="{{ $product->id }}">
                                    <td class="min-w-56">
                                        <x-ui.sku :value="$product->sku" />
                                        <p class="mt-0.5 text-xs text-ink-500">{{ $product->name }} · {{ $productListings->count() }} listing</p>
                                    </td>
                                    @if ($canViewCost)
                                        <td class="text-right text-sm tabular-nums" data-cost>{{ $quote?->cost !== null ? Money::format($quote->cost) : '—' }}</td>
                                    @endif
                                    <td class="text-right">
                                        @if ($canUpdate)
                                            <x-text-input form="base-form" name="base[{{ $product->id }}]" type="number" min="0" step="1"
                                                          :value="$product->base_price !== null ? (float) $product->base_price : ''" class="w-32 text-right" />
                                        @else
                                            <span class="text-sm tabular-nums">{{ $product->base_price !== null ? Money::format($product->base_price) : '—' }}</span>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        @if ($canUpdate)
                                            <x-text-input form="override-form" name="override[{{ $product->id }}]" type="number" min="0" step="1"
                                                          :value="isset($overrides[$product->id]) ? (float) $overrides[$product->id] : ''"
                                                          placeholder="ikut aturan" class="w-32 text-right" />
                                        @else
                                            <span class="text-sm tabular-nums">{{ isset($overrides[$product->id]) ? Money::format($overrides[$product->id]) : '—' }}</span>
                                        @endif
                                    </td>
                                    <td class="text-right text-sm tabular-nums" data-price>
                                        @if ($quote?->price !== null)
                                            <span class="font-medium text-ink-950">{{ Money::format($quote->price) }}</span>
                                            <p class="text-xs text-ink-500">{{ $sourceLabel($quote) }}</p>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    @if ($canViewCost)
                                        <td class="text-right text-sm tabular-nums" data-floor>{{ $quote?->floor !== null ? Money::format($quote->floor) : '—' }}</td>
                                    @endif
                                    <td class="text-right text-xs tabular-nums text-ink-700">
                                        @foreach ($productListings->take(3) as $listing)
                                            <p title="{{ $listing->title }}">{{ $listing->channel_price !== null ? Money::format($listing->channel_price) : '—' }}
                                                @if ($listing->price_pushed !== null)<span class="text-ink-400">(kirim {{ Money::format($listing->price_pushed) }})</span>@endif
                                            </p>
                                        @endforeach
                                    </td>
                                    <td class="text-xs" data-status="{{ $quote?->status }}">
                                        @if (! $quote || $quote->status === PriceQuote::NO_PRICE)
                                            <x-ui.badge>Tidak dikelola</x-ui.badge>
                                        @elseif (! $quote->sendable())
                                            <x-ui.badge variant="danger">Ditahan</x-ui.badge>
                                            <p class="mt-0.5 text-rose-700">{{ $quote->message() }}</p>
                                        @elseif ($pending)
                                            <x-ui.badge variant="warning">Akan dikirim</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="success">Sama</x-ui.badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <x-ui.pagination :paginator="$products" />
            @endif
        </div>

        <div class="grid gap-4 xl:grid-cols-2">
            <div class="rounded-2xl border border-ink-100 bg-white p-5" data-preview>
                <h2 class="text-sm font-semibold text-ink-950">Pratinjau kiriman berikutnya ({{ number_format($preview->count()) }} listing)</h2>
                <p class="mt-1 text-xs text-ink-500">
                    @if ($account->price_push_enabled && $syncEnabled)
                        Dikirim pada jalan berikutnya.
                    @else
                        Tidak dikirim selama kirim harga toko ini mati{{ $syncEnabled ? '' : ' atau sinkron server mati' }}.
                    @endif
                </p>
                @if ($preview->isEmpty())
                    <p class="mt-3 text-xs text-ink-500">Tidak ada harga yang berubah.</p>
                @else
                    <ul class="mt-3 divide-y divide-ink-100 text-xs">
                        @foreach ($preview->take(50) as $listing)
                            <li class="flex items-center justify-between gap-3 py-1.5" data-preview-listing="{{ $listing->id }}">
                                <span class="min-w-0 truncate">{{ $listing->title }}@if ($listing->variant_name) · {{ $listing->variant_name }}@endif</span>
                                <span class="shrink-0 tabular-nums">
                                    {{ $listing->price_pushed !== null ? Money::format($listing->price_pushed) : ($listing->channel_price !== null ? Money::format($listing->channel_price) : '—') }}
                                    → <span class="font-medium text-ink-950">{{ Money::format($quotes[$listing->product_id]->price) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($preview->count() > 50)
                        <p class="mt-2 text-xs text-ink-500">dan {{ number_format($preview->count() - 50) }} listing lain.</p>
                    @endif
                @endif
            </div>

            <div class="rounded-2xl border border-ink-100 bg-white p-5" data-history>
                <h2 class="text-sm font-semibold text-ink-950">Riwayat perubahan harga</h2>
                @if ($changes->isEmpty())
                    <p class="mt-3 text-xs text-ink-500">Belum ada perubahan.</p>
                @else
                    <ul class="mt-3 divide-y divide-ink-100 text-xs">
                        @foreach ($changes as $change)
                            <li class="py-1.5" data-change="{{ $change->id }}">
                                <span class="text-ink-950">{{ $change->fieldLabel() }}</span>
                                @if ($change->product) <x-ui.sku :value="$change->product->sku" /> @endif
                                @if ($change->scope_key) <span class="text-ink-500">({{ $change->scope_key === 'default' ? 'bawaan' : ($change->account?->name ?? $change->scope_key) }})</span> @endif
                                : {{ $change->old_value ?? '—' }} → {{ $change->new_value ?? '—' }}
                                <span class="text-ink-500">· {{ $change->user?->name ?? 'sistem' }}, {{ $change->created_at?->format('d M Y H:i') }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    @endif
</x-app-layout>
