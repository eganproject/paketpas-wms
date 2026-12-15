@php
    // Galat dan isian lama hanya untuk formulir paket baru; baris paket yang
    // sudah ada memakai nama kolom yang sama sehingga galatnya akan dobel.
    $isNew = $prefix === 'new';
    $err = fn (string $field) => $isNew ? $errors->get($field) : [];
    $val = fn (string $field, $default = null) => $isNew ? old($field, $default) : ($plan?->{$field} ?? $default);
@endphp
<div class="grid gap-3 md:grid-cols-4">
    <x-ui.field label="Nama" for="{{ $prefix }}_name" :error="$err('name')" required>
        <x-text-input id="{{ $prefix }}_name" name="name" :value="$val('name')" required />
    </x-ui.field>
    <x-ui.field label="Harga bulanan (Rp)" for="{{ $prefix }}_price_monthly" :error="$err('price_monthly')" required>
        <x-text-input id="{{ $prefix }}_price_monthly" name="price_monthly" type="number" min="0" :value="$val('price_monthly', 0)" required />
    </x-ui.field>
    <x-ui.field label="Harga tahunan (Rp)" for="{{ $prefix }}_price_yearly" :error="$err('price_yearly')" required>
        <x-text-input id="{{ $prefix }}_price_yearly" name="price_yearly" type="number" min="0" :value="$val('price_yearly', 0)" required />
    </x-ui.field>
    <x-ui.field label="Hari uji coba" info="Kosong = ikut lama uji coba bawaan sistem." for="{{ $prefix }}_trial_days" :error="$err('trial_days')">
        <x-text-input id="{{ $prefix }}_trial_days" name="trial_days" type="number" min="0" :value="$val('trial_days')" />
    </x-ui.field>
    @foreach (['max_stores' => 'Maks. toko', 'max_users' => 'Maks. pengguna', 'max_orders_per_month' => 'Maks. pesanan/bulan', 'max_skus' => 'Maks. SKU'] as $field => $label)
        <x-ui.field :label="$label" for="{{ $prefix }}_{{ $field }}" :error="$err($field)">
            <x-text-input id="{{ $prefix }}_{{ $field }}" name="{{ $field }}" type="number" min="0" :value="$val($field)" placeholder="tanpa batas" />
        </x-ui.field>
    @endforeach
    <x-ui.field label="Urutan" for="{{ $prefix }}_sort_order" :error="$err('sort_order')">
        <x-text-input id="{{ $prefix }}_sort_order" name="sort_order" type="number" min="0" :value="$val('sort_order', 0)" />
    </x-ui.field>
    <x-ui.field label="Keterangan" for="{{ $prefix }}_description" :error="$err('description')" class="md:col-span-2">
        <x-text-input id="{{ $prefix }}_description" name="description" :value="$val('description')" />
    </x-ui.field>
    <label class="flex items-center gap-2 text-sm text-ink-700">
        <input type="checkbox" name="is_active" value="1" @checked($plan?->is_active) class="rounded border-ink-300">
        Aktif (bisa dipilih)
    </label>
</div>
