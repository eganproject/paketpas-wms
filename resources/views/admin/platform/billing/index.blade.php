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
            Job tagihan harian mati (BILLING_SCHEDULER_ENABLED). Invoice, tunggakan, dan penangguhan tidak berjalan otomatis.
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
                        <x-ui.button type="submit" icon="check">Konfirmasi lunas</x-ui.button>
                    </form>
                    <form method="POST" action="{{ route('admin.platform.billing.payments.reject', $payment->id) }}" class="flex gap-2">
                        @csrf
                        <x-text-input name="review_note" placeholder="Alasan tolak" required class="w-40" />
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
                    @foreach ($tenants as $tenant)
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
                                                <option value="{{ $plan->id }}" @selected($sub?->plan_id === $plan->id)>{{ $plan->name }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        <x-ui.select name="billing_cycle" class="w-28">
                                            @foreach (Subscription::CYCLES as $key => $label)
                                                <option value="{{ $key }}" @selected($sub?->billing_cycle === $key)>{{ $label }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        <x-ui.button type="submit" variant="secondary">{{ $sub ? 'Ganti paket' : 'Mulai uji coba' }}</x-ui.button>
                                    </form>
                                    @if ($sub && $sub->status !== Subscription::CANCELLED)
                                        <div class="flex gap-2">
                                            <form method="POST" action="{{ route('admin.platform.billing.cancel', $tenant) }}">
                                                @csrf
                                                <input type="hidden" name="mode" value="{{ $sub->cancel_at_period_end ? 'undo' : 'period_end' }}">
                                                <x-ui.button type="submit" variant="secondary">{{ $sub->cancel_at_period_end ? 'Batal berhenti' : 'Berhenti di akhir periode' }}</x-ui.button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.platform.billing.cancel', $tenant) }}" class="flex items-center gap-2">
                                                @csrf
                                                <input type="hidden" name="mode" value="now">
                                                <label class="flex items-center gap-1 text-xs text-ink-500"><input type="checkbox" name="confirm" value="1" class="rounded border-ink-300"> yakin</label>
                                                <x-ui.button type="submit" variant="danger">Hentikan sekarang</x-ui.button>
                                            </form>
                                        </div>
                                    @elseif ($sub)
                                        <form method="POST" action="{{ route('admin.platform.billing.reactivate', $tenant) }}">
                                            @csrf
                                            <x-ui.button type="submit" variant="secondary">Aktifkan lagi (terbitkan invoice)</x-ui.button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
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
                                            <x-text-input name="reference" placeholder="Ref. transfer" required class="w-36" />
                                            <x-ui.button type="submit" variant="secondary">Catat lunas</x-ui.button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.platform.billing.invoices.void', $invoice->id) }}">
                                            @csrf
                                            <x-ui.button type="submit" variant="secondary">Batalkan</x-ui.button>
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
