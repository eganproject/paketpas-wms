@php
    use App\Models\Invoice;
    $seller = $invoice->seller ?? [];
    $buyer = $invoice->buyer ?? [];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 20px; margin: 0; }
        .muted { color: #6b7280; }
        table { width: 100%; border-collapse: collapse; }
        .items th, .items td { border-bottom: 1px solid #e5e7eb; padding: 6px 4px; text-align: left; }
        .right { text-align: right !important; }
        .status { display: inline-block; padding: 2px 8px; border-radius: 4px; font-weight: bold; }
        .paid { background: #d1fae5; color: #065f46; }
        .open { background: #fef3c7; color: #92400e; }
        .void { background: #e5e7eb; color: #374151; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="vertical-align: top;">
                <h1>INVOICE</h1>
                <p class="muted">{{ $invoice->number }}</p>
                <span class="status {{ $invoice->status }}">{{ $invoice->statusLabel() }}</span>
            </td>
            <td class="right" style="vertical-align: top;">
                <strong>{{ $seller['name'] ?? 'Paketpas' }}</strong><br>
                @if (! empty($seller['address'])){!! nl2br(e($seller['address'])) !!}<br>@endif
                @if (! empty($seller['tax_id']))NPWP: {{ $seller['tax_id'] }}<br>@endif
                @if (! empty($seller['email'])){{ $seller['email'] }}@endif
            </td>
        </tr>
    </table>

    <table style="margin-top: 18px;">
        <tr>
            <td style="vertical-align: top;">
                <span class="muted">Ditagihkan kepada</span><br>
                <strong>{{ $buyer['name'] ?? '-' }}</strong>
            </td>
            <td class="right" style="vertical-align: top;">
                Tanggal: {{ $invoice->issued_at->translatedFormat('j F Y') }}<br>
                Jatuh tempo: {{ $invoice->due_at->translatedFormat('j F Y') }}<br>
                @if ($invoice->paid_at)Dibayar: {{ $invoice->paid_at->translatedFormat('j F Y') }}<br>@endif
                @if ($invoice->isOneTime())
                    Tagihan sekali bayar
                @else
                    Periode: {{ $invoice->period_start->translatedFormat('j M Y') }} s/d {{ $invoice->period_end->translatedFormat('j M Y') }}
                @endif
            </td>
        </tr>
    </table>

    <table class="items" style="margin-top: 18px;">
        <thead>
            <tr><th>Keterangan</th><th class="right">Qty</th><th class="right">Harga</th><th class="right">Jumlah</th></tr>
        </thead>
        <tbody>
            @foreach ($invoice->items as $item)
                <tr>
                    <td>{{ $item->description }}</td>
                    <td class="right">{{ $item->quantity }}</td>
                    <td class="right">{{ Invoice::rupiah($item->unit_amount) }}</td>
                    <td class="right">{{ Invoice::rupiah($item->amount) }}</td>
                </tr>
            @endforeach
            <tr><td colspan="3" class="right">Subtotal</td><td class="right">{{ Invoice::rupiah($invoice->subtotal) }}</td></tr>
            @if ($invoice->tax_label)
                <tr><td colspan="3" class="right">{{ $invoice->tax_label }} {{ rtrim(rtrim(number_format((float) $invoice->tax_rate, 2, ',', '.'), '0'), ',') }}%</td><td class="right">{{ Invoice::rupiah($invoice->tax_amount) }}</td></tr>
            @endif
            <tr><td colspan="3" class="right"><strong>Total ({{ $invoice->currency }})</strong></td><td class="right"><strong>{{ Invoice::rupiah($invoice->total) }}</strong></td></tr>
        </tbody>
    </table>

    @if ($invoice->status === 'open')
        <p style="margin-top: 18px;">Cantumkan nomor invoice {{ $invoice->number }} sebagai berita transfer.</p>
    @endif
</body>
</html>
