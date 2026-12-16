{{--
    PO untuk pemasok (dikirim lewat PDF atau tautan WhatsApp). Dirender
    dompdf, jadi CSS-nya sederhana. Draf diberi tanda karena belum disetujui.
--}}
@php
    use App\Purchasing\PurchaseOrderShare;
    $rupiah = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
    $supplier = $order->supplier;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Purchase Order {{ $order->code }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; color: #111; }
        h1 { font-size: 16pt; margin: 0; }
        .muted { color: #666; }
        .small { font-size: 8pt; }
        .head { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; }
        .box { width: 100%; border-collapse: collapse; margin: 12px 0; }
        .box td { border: 1px solid #ccc; padding: 6px 8px; vertical-align: top; width: 50%; }
        table.list { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.list th { background: #111; color: #fff; font-size: 8.5pt; text-align: left; padding: 5px; }
        table.list td { border-bottom: 1px solid #ddd; padding: 5px; }
        table.list tr.total td { border-top: 2px solid #111; font-weight: bold; }
        .right { text-align: right; }
        .code { font-family: "DejaVu Sans Mono", monospace; }
        .draft { color: #b91c1c; font-weight: bold; border: 2px solid #b91c1c; padding: 2px 6px; display: inline-block; }
        .sign { width: 100%; margin-top: 36px; border-collapse: collapse; }
        .sign td { width: 50%; text-align: center; vertical-align: bottom; padding-top: 60px; }
        .sign span { display: inline-block; border-top: 1px solid #111; padding-top: 3px; min-width: 160px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <h1>Purchase Order</h1>
                <p class="muted">Nomor <strong style="color:#111">{{ $order->code }}</strong> · {{ $order->date->translatedFormat('d F Y') }}</p>
                @if ($order->isDraft())
                    <span class="draft">DRAF — BELUM DISETUJUI</span>
                @endif
            </td>
            <td style="text-align:right;">
                <strong>{{ $tenant?->name }}</strong><br>
                @if ($tenant?->address) <span class="small">{{ $tenant->address }}</span><br> @endif
                @if ($tenant?->contact_phone) <span class="small">{{ $tenant->contact_phone }}</span><br> @endif
                @if ($tenant?->contact_email) <span class="small">{{ $tenant->contact_email }}</span> @endif
            </td>
        </tr>
    </table>

    <table class="box">
        <tr>
            <td>
                <span class="muted small">Kepada pemasok</span><br>
                <strong>{{ $supplier?->name ?? '—' }}</strong><br>
                @if ($supplier?->contact_name) {{ $supplier->contact_name }}<br> @endif
                @if ($supplier?->phone) {{ $supplier->phone }}<br> @endif
                @if ($supplier?->address) <span class="small">{{ $supplier->address }}</span> @endif
            </td>
            <td>
                <span class="muted small">Pengiriman</span><br>
                Dikirim ke: {{ $order->warehouse?->name ?? '—' }}<br>
                @if ($order->warehouse?->address) <span class="small">{{ $order->warehouse->address }}</span><br> @endif
                Diharapkan datang: {{ $order->expected_date?->translatedFormat('d F Y') ?? '—' }}<br>
                @if ($order->reference) Referensi: {{ $order->reference }} @endif
            </td>
        </tr>
    </table>

    <table class="list">
        <thead>
            <tr>
                <th style="width: 24px;">No</th>
                <th>Barang</th>
                <th class="right">Jumlah</th>
                <th>Satuan</th>
                <th class="right">Harga</th>
                <th class="right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $item)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ PurchaseOrderShare::itemLabel($item) }}@if ($item->note && ! str_starts_with($item->note, 'Otomatis:'))<br><span class="small muted">{{ $item->note }}</span>@endif</td>
                    <td class="right">{{ PurchaseOrderShare::quantity($item->quantity) }}</td>
                    <td>{{ $item->unit }}</td>
                    <td class="right">{{ $rupiah($item->unit_price) }}</td>
                    <td class="right">{{ $rupiah($item->quantity * $item->unit_price) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="5">Total</td>
                <td class="right">{{ $rupiah($order->total) }}</td>
            </tr>
        </tbody>
    </table>

    <p class="small muted">Mohon cantumkan nomor <strong>{{ $order->code }}</strong> pada surat jalan dan faktur.</p>

    <table class="sign">
        <tr>
            <td><span>Pemesan<br>{{ $order->user?->name ?? $tenant?->name }}</span></td>
            <td><span>Pemasok</span></td>
        </tr>
    </table>
</body>
</html>
