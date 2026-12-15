<div class="grid gap-3 md:grid-cols-4">
    <x-ui.field label="Nama" for="{{ $prefix }}_name" required>
        <x-text-input id="{{ $prefix }}_name" name="name" :value="$plan?->name" required />
    </x-ui.field>
    <x-ui.field label="Harga bulanan (Rp)" for="{{ $prefix }}_price_monthly" required>
        <x-text-input id="{{ $prefix }}_price_monthly" name="price_monthly" type="number" min="0" :value="$plan?->price_monthly ?? 0" required />
    </x-ui.field>
    <x-ui.field label="Harga tahunan (Rp)" for="{{ $prefix }}_price_yearly" required>
        <x-text-input id="{{ $prefix }}_price_yearly" name="price_yearly" type="number" min="0" :value="$plan?->price_yearly ?? 0" required />
    </x-ui.field>
    <x-ui.field label="Hari uji coba" info="Kosong = bawaan config." for="{{ $prefix }}_trial_days">
        <x-text-input id="{{ $prefix }}_trial_days" name="trial_days" type="number" min="0" :value="$plan?->trial_days" />
    </x-ui.field>
    @foreach (['max_stores' => 'Maks. toko', 'max_users' => 'Maks. pengguna', 'max_orders_per_month' => 'Maks. pesanan/bulan', 'max_skus' => 'Maks. SKU'] as $field => $label)
        <x-ui.field :label="$label" for="{{ $prefix }}_{{ $field }}">
            <x-text-input id="{{ $prefix }}_{{ $field }}" name="{{ $field }}" type="number" min="0" :value="$plan?->{$field}" placeholder="tanpa batas" />
        </x-ui.field>
    @endforeach
    <x-ui.field label="Urutan" for="{{ $prefix }}_sort_order">
        <x-text-input id="{{ $prefix }}_sort_order" name="sort_order" type="number" min="0" :value="$plan?->sort_order ?? 0" />
    </x-ui.field>
    <x-ui.field label="Keterangan" for="{{ $prefix }}_description" class="md:col-span-2">
        <x-text-input id="{{ $prefix }}_description" name="description" :value="$plan?->description" />
    </x-ui.field>
    <label class="flex items-center gap-2 text-sm text-ink-700">
        <input type="checkbox" name="is_active" value="1" @checked($plan?->is_active) class="rounded border-ink-300">
        Aktif (bisa dipilih)
    </label>
</div>
