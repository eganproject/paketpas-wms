@php
    use App\Models\Invoice;
    use App\Models\Subscription;
    $tone = [
        Subscription::TRIALING => 'blue', Subscription::ACTIVE => 'green', Subscription::PAST_DUE => 'warning',
        Subscription::SUSPENDED => 'red', Subscription::CANCELLED => 'gray',
    ];
    $activePlans = $plans->where('is_active', true);
@endphp

<x-app-layout title="Tagihan Klien">
    <x-ui.page-header title="Tagihan Klien" icon="report"
                      subtitle="Khusus admin platform. Langganan, invoice, dan konfirmasi transfer semua klien. Data operasional klien tidak dibuka di sini." />

    @if (! config('billing.scheduler_enabled'))
        <div class="mb-5 rounded-2xl border border-ink-100 bg-ink-50 p-4 text-sm text-ink-600" data-scheduler-off>
            Penagihan otomatis sedang nonaktif (BILLING_SCHEDULER_ENABLED). Invoice, tunggakan, dan penangguhan tidak berjalan sendiri.
        </div>
    @endif

    <div class="mb-5 overflow-hidden rounded-2xl border border-ink-100 bg-white" data-pending-payments>
        <div class="border-b border-ink-100 px-5 py-3 text-sm font-semibold text-ink-950">Konfirmasi transfer menunggu ({{ $pending->count() }})</div>
        @forelse ($pending as $payment)
            <div class="flex flex-col gap-3 border-b border-ink-50 px-5 py-4 lg:flex-row lg:items-center lg:justify-between" data-payment="{{ $payment->id }}">
                <div class="text-sm">
                    <p class="font-medium text-ink-950">{{ $tenantNames[$payment->tenant_id] ?? 'Tenant '.$payment->tenant_id }} · {{ $payment->invoice?->number }}</p>
                    <p class="text-ink-500">{{ Invoice::rupiah($payment->amount) }} · ref. {{ $payment->reference ?: '-' }} · {{ $payment->created_at?->translatedFormat('j M Y H:i') }}</p>
                    @if ($payment->note)<p class="text-xs text-ink-400">{{ $payment->note }}</p>@endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('admin.platform.billing.payments.confirm', $payment->id) }}">
                        @csrf
                        <x-ui.button type="submit" icon="check"
                                     data-confirm="Konfirmasi transfer ini lunas?"
                                     data-confirm-text="Invoice ditandai lunas dan langganan klien diperpanjang."
                                     data-confirm-button="Ya, lunas">Konfirmasi lunas</x-ui.button>
                    </form>
                    <form method="POST" action="{{ route('admin.platform.billing.payments.reject', $payment->id) }}" class="flex gap-2">
                        @csrf
                        <div>
                            <x-text-input name="review_note" placeholder="Alasan tolak" required class="w-40" />
                            <x-input-error :messages="$errors->get('review_note')" class="mt-1" />
                        </div>
                        <x-ui.button type="submit" variant="secondary">Tolak</x-ui.button>
                    </form>
                </div>
            </div>
        @empty
            <p class="px-5 py-4 text-sm text-ink-400">Tidak ada yang menunggu.</p>
        @endforelse
    </div>

    <div class="mb-5 overflow-hidden rounded-2xl border border-ink-100 bg-white" data-tenants>
        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr><th>Klien</th><th>Paket</th><th>Status</th><th>Sampai</th><th>Peringatan</th><th class="text-right">Aksi</th></tr>
                </thead>
                <tbody>
                    @forelse ($tenants as $tenant)
                        @php $sub = $subscriptions->get($tenant->id); @endphp
                        <tr class="align-top" data-tenant-row="{{ $tenant->id }}">
                            <td class="text-sm font-medium text-ink-950">{{ $tenant->name }}</td>
                            <td class="text-sm">{{ $sub ? $sub->plan?->name.' · '.(Subscription::CYCLES[$sub->billing_cycle] ?? '') : 'Tanpa paket (tidak dibatasi)' }}</td>
                            <td>
                                @if ($sub)
                                    <x-ui.badge :variant="$tone[$sub->status] ?? 'gray'">{{ $sub->statusLabel() }}</x-ui.badge>
                                    @if ($sub->cancel_at_period_end)<p class="mt-1 text-xs text-ink-400">berhenti di akhir periode</p>@endif
                                @endif
                            </td>
                            <td class="text-sm">{{ $sub?->paidThrough()?->translatedFormat('j M Y') }}</td>
                            <td class="text-xs text-amber-700">
                                @foreach ($warnings->get($tenant->id, []) as $w)
                                    <div>{{ $w['label'] }} {{ $w['used'] }}/{{ $w['limit'] }}</div>
                                @endforeach
                            </td>
                            <td class="text-right">
                                <div class="flex flex-col items-end gap-2">
                                    <form method="POST" class="flex gap-2"
                                          action="{{ $sub ? route('admin.platform.billing.plan', $tenant) : route('admin.platform.billing.trial', $tenant) }}">
                                        @csrf
                                        @if ($sub) @method('PUT') @endif
                                        <x-ui.select name="plan_id" class="w-36">
                                            @foreach ($sub ? $plans : $activePlans as $plan)
                                                <option value="{{ $plan->id }}" @selected($sub?->plan_id === $plan->id)>{{ $plan->name }}{{ $plan->moduleCodes() ? ' + '.collect($plan->moduleCodes())->map(fn ($m) => \App\Billing\ModuleAccess::label($m))->implode(', ') : '' }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        <x-ui.select name="billing_cycle" class="w-28">
                                            @foreach (Subscription::CYCLES as $key => $label)
                                                <option value="{{ $key }}" @selected($sub?->billing_cycle === $key)>{{ $label }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        <x-ui.button type="submit" variant="secondary"
                                                     :data-confirm="$sub ? 'Ganti paket klien ini?' : 'Mulai uji coba untuk klien ini?'"
                                                     :data-confirm-text="$sub ? 'Paket dan batas pemakaian klien langsung berubah.' : 'Klien mulai masa uji coba dengan paket yang dipilih.'"
                                                     data-confirm-button="Ya, lanjutkan">{{ $sub ? 'Ganti paket' : 'Mulai uji coba' }}</x-ui.button>
                                    </form>
                                    @if ($sub && $sub->status !== Subscription::CANCELLED)
                                        <div class="flex gap-2">
                                            <form method="POST" action="{{ route('admin.platform.billing.cancel', $tenant) }}">
                                                @csrf
                                                <input type="hidden" name="mode" value="{{ $sub->cancel_at_period_end ? 'undo' : 'period_end' }}">
                                                <x-ui.button type="submit" variant="secondary"
                                                             :data-confirm="$sub->cancel_at_period_end ? null : 'Hentikan langganan di akhir periode?'"
                                                             data-confirm-text="Klien tetap bisa memakai aplikasi sampai periode yang sudah dibayar habis."
                                                             data-confirm-button="Ya, hentikan">{{ $sub->cancel_at_period_end ? 'Batal berhenti' : 'Berhenti di akhir periode' }}</x-ui.button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.platform.billing.cancel', $tenant) }}" class="flex items-center gap-2"
                                                  data-confirm="Hentikan langganan {{ $tenant->name }} sekarang?"
                                                  data-confirm-text="Klien langsung hanya bisa melihat data dan tidak bisa mengubah apa pun sampai diaktifkan lagi."
                                                  data-confirm-button="Ya, hentikan sekarang" data-confirm-variant="danger">
                                                @csrf
                                                <input type="hidden" name="mode" value="now">
                                                <input type="hidden" name="confirm" value="1">
                                                <x-ui.button type="submit" variant="danger">Hentikan sekarang</x-ui.button>
                                            </form>
                                        </div>
                                    @elseif ($sub)
                                        <form method="POST" action="{{ route('admin.platform.billing.reactivate', $tenant) }}">
                                            @csrf
                                            <x-ui.button type="submit" variant="secondary"
                                                         data-confirm="Aktifkan lagi langganan ini?"
                                                         data-confirm-text="Invoice baru diterbitkan untuk klien."
                                                         data-confirm-button="Ya, aktifkan">Aktifkan lagi (terbitkan invoice)</x-ui.button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-sm text-ink-400">Belum ada klien.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white" data-open-invoices>
        <div class="border-b border-ink-100 px-5 py-3 text-sm font-semibold text-ink-950">Invoice belum dibayar</div>
        @if ($openInvoices->isEmpty())
            <p class="px-5 py-4 text-sm text-ink-400">Tidak ada.</p>
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead><tr><th>Nomor</th><th>Klien</th><th>Jatuh tempo</th><th class="text-right">Total</th><th class="text-right">Aksi</th></tr></thead>
                    <tbody>
                        @foreach ($openInvoices as $invoice)
                            <tr data-open-invoice="{{ $invoice->number }}">
                                <td class="font-mono text-sm"><a class="hover:underline" href="{{ route('admin.platform.billing.invoices.pdf', $invoice->id) }}">{{ $invoice->number }}</a></td>
                                <td class="text-sm">{{ $tenantNames[$invoice->tenant_id] ?? $invoice->tenant_id }}</td>
                                <td class="text-sm">{{ $invoice->due_at->translatedFormat('j M Y') }}</td>
                                <td class="text-right text-sm">{{ Invoice::rupiah($invoice->total) }}</td>
                                <td class="text-right">
                                    <div class="flex justify-end gap-2">
                                        <form method="POST" action="{{ route('admin.platform.billing.invoices.record', $invoice->id) }}" class="flex gap-2">
                                            @csrf
                                            <div>
                                                <x-text-input name="reference" placeholder="Ref. transfer" required class="w-36" />
                                                <x-input-error :messages="$errors->get('reference')" class="mt-1" />
                                            </div>
                                            <x-ui.button type="submit" variant="secondary"
                                                         data-confirm="Catat invoice ini lunas?"
                                                         data-confirm-text="Invoice ditandai lunas dengan referensi transfer yang diisi."
                                                         data-confirm-button="Ya, catat lunas">Catat lunas</x-ui.button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.platform.billing.invoices.void', $invoice->id) }}">
                                            @csrf
                                            <x-ui.button type="submit" variant="secondary"
                                                         data-confirm="Batalkan invoice {{ $invoice->number }}?"
                                                         data-confirm-text="Invoice ini tidak bisa dibayar lagi setelah dibatalkan."
                                                         data-confirm-button="Ya, batalkan invoice" data-confirm-variant="danger">Batalkan invoice</x-ui.button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-app-layout>
