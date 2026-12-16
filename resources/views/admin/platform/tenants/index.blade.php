<x-app-layout title="Klien">
    <x-ui.page-header title="Klien" icon="users"
                      subtitle="Khusus admin platform. Data operasional tiap klien tetap terpisah dan tidak tampil di sini." />

    @if (session('stock_api_token'))
        <div class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p class="font-semibold">Token API stok untuk {{ session('stock_api_token')['tenant'] }}</p>
            <p class="mt-1 text-xs text-amber-800">Salin sekarang. Token ini hanya ditampilkan sekali.</p>
            <p class="mt-2 select-all break-all font-mono text-sm" data-stock-api-token>{{ session('stock_api_token')['token'] }}</p>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.platform.tenants.store') }}"
          class="mb-5 rounded-2xl border border-ink-100 bg-white p-5">
        @csrf
        <div class="mb-4">
            <h2 class="text-sm font-semibold text-ink-950">Klien baru</h2>
            <p class="mt-1 text-xs text-ink-400">Membuat tenant, tiga role bawaan, dan admin pertamanya (Super Admin di klien itu).</p>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
            <x-ui.field label="Nama klien" for="name" :error="$errors->get('name')" required>
                <x-text-input id="name" name="name" :value="old('name')" required />
            </x-ui.field>
            <x-ui.field label="Kode singkat" info="Unik, huruf kecil. Kosongkan untuk dibuat dari nama." for="slug" :error="$errors->get('slug')">
                <x-text-input id="slug" name="slug" :value="old('slug')" />
            </x-ui.field>
            <x-ui.field label="Nama admin pertama" for="admin_name" :error="$errors->get('admin_name')" required>
                <x-text-input id="admin_name" name="admin_name" :value="old('admin_name')" required />
            </x-ui.field>
            <x-ui.field label="Email admin pertama" info="Dipakai untuk login. Harus belum terdaftar di Paketpas." for="admin_email" :error="$errors->get('admin_email')" required>
                <x-text-input id="admin_email" name="admin_email" type="email" :value="old('admin_email')" required />
            </x-ui.field>
            <x-ui.field label="Sandi sementara" info="Minimal 8 karakter. Minta admin klien menggantinya setelah login." for="admin_password" :error="$errors->get('admin_password')" required>
                <x-text-input id="admin_password" name="admin_password" type="password" autocomplete="new-password" required />
            </x-ui.field>
        </div>
        <div class="mt-4 flex justify-end">
            <x-ui.button type="submit" icon="plus">Buat klien</x-ui.button>
        </div>
    </form>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Nama</th>
                        <th>Kode</th>
                        <th>Pengguna</th>
                        <th>Token API stok</th>
                        <th>Modul</th>
                        <th>Status</th>
                        <th class="text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tenants as $tenant)
                        <tr class="align-top" x-data="{ active: {{ $tenant->is_active ? 'true' : 'false' }} }">
                            <td class="text-sm text-ink-500">{{ $tenant->id }}</td>
                            <td>
                                <form id="update-tenant-{{ $tenant->id }}" method="POST"
                                      action="{{ route('admin.platform.tenants.update', $tenant) }}" class="hidden">
                                    @csrf
                                    @method('PUT')
                                </form>
                                <x-text-input name="name" :value="$tenant->name" form="update-tenant-{{ $tenant->id }}" class="min-w-48" required />
                            </td>
                            <td class="font-mono text-sm">{{ $tenant->slug }}</td>
                            <td class="text-sm">{{ $tenant->users_count }}</td>
                            <td class="text-sm text-ink-600">{{ $tenant->stock_api_token_hash ? 'Ada' : 'Belum ada' }}</td>
                            <td class="space-y-1">
                                @foreach (\App\Billing\ModuleAccess::MODULES as $code => $module)
                                    @php $state = $moduleState[$tenant->id][$code]; @endphp
                                    <div data-tenant-module="{{ $code }}" data-enabled="{{ $state['enabled'] ? 'yes' : 'no' }}">
                                        <p class="text-xs text-ink-500">{{ $module['label'] }}:
                                            <x-ui.badge :variant="$state['enabled'] ? 'green' : 'gray'">{{ $state['enabled'] ? 'Terbuka' : 'Tertutup' }}</x-ui.badge>
                                        </p>
                                        <x-ui.select name="modules[{{ $code }}]" form="update-tenant-{{ $tenant->id }}" class="mt-1 w-36">
                                            @foreach (\App\Billing\ModuleAccess::OVERRIDE_LABELS as $mode => $label)
                                                <option value="{{ $mode }}" @selected($state['source'] === $mode)>{{ $label }}</option>
                                            @endforeach
                                        </x-ui.select>
                                    </div>
                                @endforeach
                            </td>
                            <td>
                                <input type="hidden" name="is_active" value="0" form="update-tenant-{{ $tenant->id }}">
                                <label class="inline-flex cursor-pointer items-center gap-2">
                                    <input type="checkbox" name="is_active" value="1" form="update-tenant-{{ $tenant->id }}"
                                           @checked($tenant->is_active) x-model="active"
                                           class="rounded border-ink-300 text-ink-950 focus:ring-ink-950">
                                    <span class="text-sm text-ink-600">Aktif</span>
                                </label>
                            </td>
                            <td>
                                <div class="flex items-center justify-end gap-1">
                                    <x-ui.button type="submit" form="update-tenant-{{ $tenant->id }}"
                                                 variant="secondary" size="sm" icon="check"
                                                 x-bind:data-confirm="{{ $tenant->is_active ? 'true' : 'false' }} && ! active ? 'Nonaktifkan {{ e(addslashes($tenant->name)) }}?' : null"
                                                 data-confirm-text="Semua pengguna klien ini langsung tidak bisa masuk, termasuk aplikasi HP dan API stok."
                                                 data-confirm-button="Ya, nonaktifkan" data-confirm-variant="danger">Simpan</x-ui.button>
                                    <form method="POST" action="{{ route('admin.platform.tenants.stock-api-token', $tenant) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="ghost" size="sm" icon="key"
                                                     data-confirm="Buat token API stok baru?"
                                                     data-confirm-text="Token lama langsung tidak berlaku. Sistem klien yang memakainya harus diganti ke token baru."
                                                     data-confirm-button="Ya, buat token baru">Token API baru</x-ui.button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-6 text-center text-sm text-ink-400">Belum ada klien. Tambahkan lewat formulir di atas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($errors->has('is_active'))
        <p class="mt-3 text-sm text-red-600">{{ $errors->first('is_active') }}</p>
    @endif
</x-app-layout>
