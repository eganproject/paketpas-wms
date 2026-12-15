@php
    use App\Billing\BillingState;
    use App\Billing\UsageMeter;
    use App\Models\Subscription;

    $user = auth()->user();
    $subscription = $user ? app(BillingState::class)->subscription($user->tenant_id) : null;
    $limitWarnings = [];
    if ($subscription && $user->can('billing.view')) {
        $limitWarnings = array_filter(
            app(UsageMeter::class)->warnings((int) $user->tenant_id),
            fn ($row) => $row['level'] !== UsageMeter::OK,
        );
    }
@endphp

@if ($subscription && ($subscription->isReadOnly() || $subscription->status === Subscription::PAST_DUE || $limitWarnings))
    <div class="mb-4 space-y-2" data-billing-banner>
        @if ($subscription->isReadOnly())
            <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800" data-billing-read-only>
                Langganan {{ strtolower($subscription->statusLabel()) }}: data hanya bisa dilihat dan tetap aman.
                @can('billing.view')<a class="font-semibold underline" href="{{ route('admin.billing.index') }}">Buka Langganan</a>@endcan
            </div>
        @elseif ($subscription->status === Subscription::PAST_DUE)
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-billing-past-due>
                Tagihan langganan lewat jatuh tempo. Akun hanya bisa dilihat mulai {{ $subscription->grace_ends_at?->translatedFormat('j M Y') }} bila belum dibayar.
                @can('billing.view')<a class="font-semibold underline" href="{{ route('admin.billing.index') }}">Bayar</a>@endcan
            </div>
        @endif
        @if ($limitWarnings)
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-billing-limit-warning>
                Mendekati batas paket:
                {{ collect($limitWarnings)->map(fn ($w) => $w['label'].' '.$w['used'].'/'.$w['limit'])->implode(', ') }}.
                <a class="font-semibold underline" href="{{ route('admin.billing.index') }}">Lihat pemakaian</a>
            </div>
        @endif
    </div>
@endif
