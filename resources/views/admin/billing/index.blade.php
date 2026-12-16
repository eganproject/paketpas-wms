@php
    use App\Models\Invoice;
    use App\Models\Subscription;
    use App\Billing\UsageMeter;

    $levelStyle = [
        UsageMeter::OK => ['bar' => 'bg-green-500', 'text' => 'text-ink-500'],
        UsageMeter::WARN => ['bar' => 'bg-amber-500', 'text' => 'text-amber-700'],
        UsageMeter::FULL => ['bar' => 'bg-red-500', 'text' => 'text-red-700'],
        UsageMeter::OVER => ['bar' => 'bg-red-600', 'text' => 'text-red-700'],
    ];
    $statusTone = [
        Subscription::TRIALING => 'blue', Subscription::ACTIVE => 'green', Subscription::PAST_DUE => 'warning',
        Subscription::SUSPENDED => 'red', Subscription::CANCELLED => 'gray',
    ];
@endphp

<x-app-layout title="Langganan">
    <x-ui.page-header title="Langganan Paketpas" icon="calendar"
                      subtitle="Paket, pemakaian terhadap batas paket, dan invoice. Data Anda tidak pernah dihapus karena tagihan." />

    @if (! $subscription)
        <div class="rounded-2xl border border-ink-100 bg-white" data-no-subscription>
            <x-ui.empty-state icon="calendar" title="Belum ada paket langganan"
                              description="Akun ini tidak dibatasi paket. Hubungi admin Paketpas bila ingin memilih paket." />
        </div>
    @else
        <div class="mb-5 grid gap-4 lg:grid-cols-3">
            <div class="rounded-2xl border border-ink-100 bg-white p-5 lg:col-span-1" data-plan-card>
                <p class="text-xs font-medium uppercase tracking-wide text-ink-400">Paket</p>
                <p class="mt-1 text-lg font-semibold text-ink-950">{{ $plan?->name }}</p>
                <p class="mt-1 text-sm text-ink-500">
                    {{ Subscription::CYCLES[$subscription->billing_cycle] ?? $subscription->billing_cycle }}
                    · {{ Invoice::rupiah($plan?->price($subscription->billing_cycle)) }}
                </p>
                <div class="mt-3">
                    <x-ui.badge :variant="$statusTone[$subscription->status] ?? 'gray'" data-subscription-status="{{ $subscription->status }}">
                        {{ $subscription->statusLabel() }}
                    </x-ui.badge>
                </div>
                <dl class="mt-4 space-y-1 text-sm text-ink-600">
                    @if ($subscription->status === Subscription::TRIALING)
                        <div>Uji coba sampai <strong>{{ $subscription->trial_ends_at?->translatedFormat('j M Y') }}</strong></div>
                    @elseif ($subscription->current_period_end)
                        <div>Periode sampai <strong>{{ $subscription->current_period_end->translatedFormat('j M Y') }}</strong></div>
                    @endif
                    @if ($subscription->status === Subscription::PAST_DUE && $subscription->grace_ends_at)
                        <div class="text-amber-700">Masa tenggang sampai {{ $subscription->grace_ends_at->translatedFormat('j M Y') }}. Setelah itu akun hanya bisa dilihat.</div>
                    @endif
                    @if ($subscription->isReadOnly())
                        <div class="text-red-700">Akun hanya bisa dilihat. Semua data tetap ada dan kembali bisa diubah setelah tagihan lunas.</div>
                    @endif
                    @if ($subscription->cancel_at_period_end)
                        <div class="text-ink-500">Berhenti di akhir periode ini.</div>
                    @endif
                    @foreach (\App\Billing\ModuleAccess::MODULES as $code => $module)
                        @php $moduleOn = app(\App\Billing\ModuleAccess::class)->enabled($subscription->tenant_id, $code); @endphp
                        <div data-billing-module="{{ $code }}" data-enabled="{{ $moduleOn ? 'yes' : 'no' }}">
                            {{ $module['label'] }}: <strong>{{ $moduleOn ? 'termasuk' : 'tidak termasuk paket ini' }}</strong>
                        </div>
                    @endforeach
                </dl>
            </div>

            <div class="rounded-2xl border border-ink-100 bg-white p-5 lg:col-span-2" data-usage>
                <p class="mb-3 text-sm font-semibold text-ink-950">Pemakaian</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach ($usage as $row)
                        @php $style = $levelStyle[$row['level']]; @endphp
                        <div data-usage-row="{{ $row['metric'] }}" data-level="{{ $row['level'] }}">
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="text-ink-700">{{ $row['label'] }}</span>
                                <span class="{{ $style['text'] }}">
                                    {{ number_format($row['used'], 0, ',', '.') }}
                                    / {{ $row['limit'] === null ? 'tanpa batas' : number_format($row['limit'], 0, ',', '.') }}
                                </span>
                            </div>
                            @if ($row['limit'] !== null)
                                <div class="mt-1 h-2 rounded-full bg-ink-100">
                                    <div class="h-2 rounded-full {{ $style['bar'] }}" style="width: {{ min(100, $row['percent']) }}%"></div>
                                </div>
                            @endif
                            @if ($row['level'] === UsageMeter::WARN)
                                <p class="mt-1 text-xs text-amber-700">Mendekati batas paket.</p>
                            @elseif (in_array($row['level'], [UsageMeter::FULL, UsageMeter::OVER], true))
                                <p class="mt-1 text-xs text-red-700">
                                    {{ $row['hard'] ? 'Batas tercapai: tidak bisa menambah lagi.' : 'Batas terlewati: pesanan tetap diproses, pertimbangkan naik paket.' }}
                                </p>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        @if ($openInvoice)
            <div class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 p-5" data-open-invoice>
                <p class="text-sm font-semibold text-amber-900">
                    Invoice {{ $openInvoice->number }}: {{ Invoice::rupiah($openInvoice->total) }}, jatuh tempo {{ $openInvoice->due_at->translatedFormat('j M Y') }}
                </p>
                @if ($instructions)
                    <ul class="mt-2 space-y-0.5 text-sm text-amber-900">
                        @foreach ($instructions['lines'] as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($pendingPayment)
                    <p class="mt-3 text-sm text-amber-800" data-pending-payment>Konfirmasi transfer (ref. {{ $pendingPayment->reference ?: '-' }}) sedang diperiksa admin Paketpas.</p>
                @elseif ($instructions['ready'] ?? false)
                    @can('billing.pay')
                        <form method="POST" action="{{ route('admin.billing.invoices.pay', $openInvoice) }}" class="mt-4 grid gap-3 sm:grid-cols-3" data-pay-form>
                            @csrf
                            @if (in_array('reference', $gatewayFields, true))
                                <x-ui.field label="No. referensi transfer" for="reference" :error="$errors->get('reference')" required>
                                    <x-text-input id="reference" name="reference" :value="old('reference')" maxlength="120" required />
                                </x-ui.field>
                            @endif
                            @if (in_array('note', $gatewayFields, true))
                                <x-ui.field label="Catatan" for="note" :error="$errors->get('note')">
                                    <x-text-input id="note" name="note" :value="old('note')" maxlength="500" />
                                </x-ui.field>
                            @endif
                            <div class="flex items-end">
                                <x-ui.button type="submit" icon="check">{{ $gatewayFields === [] ? 'Bayar' : 'Kirim konfirmasi' }}</x-ui.button>
                            </div>
                        </form>
                    @endcan
                @endif
            </div>
        @endif
    @endif

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white" data-invoices>
        <div class="border-b border-ink-100 px-5 py-3 text-sm font-semibold text-ink-950">Invoice</div>
        @if ($invoices->isEmpty())
            <p class="px-5 py-6 text-sm text-ink-400">Belum ada invoice.</p>
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr><th>Nomor</th><th>Periode</th><th>Jatuh tempo</th><th class="text-right">Total</th><th>Status</th><th class="text-right">PDF</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($invoices as $invoice)
                            <tr data-invoice="{{ $invoice->number }}">
                                <td class="font-mono text-sm">{{ $invoice->number }}</td>
                                <td class="text-sm">{{ $invoice->period_start->translatedFormat('j M Y') }} s/d {{ $invoice->period_end->translatedFormat('j M Y') }}</td>
                                <td class="text-sm">{{ $invoice->due_at->translatedFormat('j M Y') }}</td>
                                <td class="text-right text-sm">{{ Invoice::rupiah($invoice->total) }}</td>
                                <td><x-ui.badge :variant="['open' => 'warning', 'paid' => 'green', 'void' => 'gray'][$invoice->status] ?? 'gray'">{{ $invoice->statusLabel() }}</x-ui.badge></td>
                                <td class="text-right"><a class="text-sm font-medium text-brand-600 hover:underline" href="{{ route('admin.billing.invoices.pdf', $invoice) }}">Unduh</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($events->isNotEmpty())
        <div class="mt-5 rounded-2xl border border-ink-100 bg-white p-5" data-events>
            <p class="mb-2 text-sm font-semibold text-ink-950">Riwayat langganan</p>
            <ul class="space-y-1 text-sm text-ink-600">
                @foreach ($events as $event)
                    <li>{{ $event->created_at?->translatedFormat('j M Y H:i') }} · {{ $event->reason }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</x-app-layout>
