@php
    use App\Models\Invoice;
    use App\Models\Plan;
    $limitFields = ['max_stores' => 'Maks. toko', 'max_users' => 'Maks. pengguna', 'max_orders_per_month' => 'Maks. pesanan/bulan', 'max_skus' => 'Maks. SKU'];
@endphp

<x-app-layout title="Paket Langganan">
    <x-ui.page-header title="Paket Langganan" icon="layers"
                      subtitle="Khusus admin platform. Harga dalam rupiah utuh. Batas kosong = tanpa batas. Paket nonaktif tidak bisa dipilih untuk klien baru." />

    @forelse ($plans as $plan)
        <form method="POST" action="{{ route('admin.platform.plans.update', $plan) }}" data-plan="{{ $plan->code }}"
              class="mb-4 rounded-2xl border border-ink-100 bg-white p-5">
            @csrf
            @method('PUT')
            <div class="mb-3 flex items-center justify-between">
                <div>
                    <p class="text-sm font-semibold text-ink-950">{{ $plan->name }} <span class="font-mono text-xs text-ink-400">{{ $plan->code }}</span></p>
                    <p class="text-xs text-ink-400">{{ $plan->subscriptions_count }} klien · {{ Invoice::rupiah($plan->price_monthly) }}/bulan · {{ Invoice::rupiah($plan->price_yearly) }}/tahun
                        · {{ $plan->moduleCodes() ? 'Termasuk '.collect($plan->moduleCodes())->map(fn ($m) => \App\Billing\ModuleAccess::label($m))->implode(', ') : 'Tanpa modul tambahan' }}</p>
                </div>
                <x-ui.badge :variant="$plan->is_active ? 'green' : 'gray'">{{ $plan->is_active ? 'Aktif' : 'Nonaktif' }}</x-ui.badge>
            </div>
            @include('admin.platform.plans.fields', ['plan' => $plan, 'prefix' => 'plan'.$plan->id])
            <div class="mt-4 flex justify-end"><x-ui.button type="submit" icon="check">Simpan</x-ui.button></div>
        </form>
    @empty
        <div class="mb-4 rounded-2xl border border-ink-100 bg-white px-5 py-6 text-center text-sm text-ink-400">Belum ada paket. Buat paket pertama lewat formulir di bawah.</div>
    @endforelse

    <form method="POST" action="{{ route('admin.platform.plans.store') }}" class="rounded-2xl border border-dashed border-ink-200 bg-white p-5" data-new-plan>
        @csrf
        <p class="mb-3 text-sm font-semibold text-ink-950">Paket baru</p>
        <x-ui.field label="Kode" info="Unik. Kosongkan untuk dibuat dari nama." for="new_code" :error="$errors->get('code')">
            <x-text-input id="new_code" name="code" :value="old('code')" />
        </x-ui.field>
        <div class="mt-3">@include('admin.platform.plans.fields', ['plan' => null, 'prefix' => 'new'])</div>
        <div class="mt-4 flex justify-end"><x-ui.button type="submit" icon="plus">Buat paket</x-ui.button></div>
    </form>
</x-app-layout>
