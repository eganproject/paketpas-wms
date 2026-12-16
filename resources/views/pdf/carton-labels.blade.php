{{--
    Label QR koli. Dirender dompdf; posisi absolut dalam milimeter seperti
    label SKU (pdf/product-labels.blade.php).

    Kiri: QR berisi alamat /k/{kode}. Kanan: kode koli, barang, isi, koli
    ke berapa, dan asal penerimaannya, supaya tetap terbaca tanpa scan.
--}}
@php
    $w = $layout['width'];
    $h = $layout['height'];
    $pad = $layout['pad'];
    $qr = $layout['qr'];
    $textLeft = $pad + $qr + 2.5;
    $textWidth = max($w - $textLeft - $pad, 10);
    $sheet = $layout['sheet'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Label QR Koli</title>
    <style>
        @page { margin: {{ $layout['margin_y'] }}mm {{ $layout['margin_x'] }}mm; }
        body { margin: 0; padding: 0; font-family: "DejaVu Sans", sans-serif; color: #000; }
        .page { position: relative; width: {{ $layout['page_width'] - 2 * $layout['margin_x'] }}mm; height: {{ $h * $layout['rows'] - 1 }}mm; overflow: hidden; }
        .break { page-break-after: always; }
        .cell { position: absolute; width: {{ $w }}mm; height: {{ $h }}mm; overflow: hidden; }
        @if ($sheet)
            .cell { border: 0.2mm dashed #c8c8c8; width: {{ $w - 0.4 }}mm; height: {{ $h - 0.4 }}mm; }
        @endif
        .qr { position: absolute; left: {{ $pad }}mm; top: {{ ($h - $qr) / 2 }}mm; width: {{ $qr }}mm; height: {{ $qr }}mm; }
        .text { position: absolute; left: {{ $textLeft }}mm; top: {{ $pad }}mm; width: {{ $textWidth }}mm; font-size: {{ $layout['font'] }}pt; line-height: 1.3; }
        .tag { font-size: {{ $layout['font'] - 1 }}pt; font-weight: bold; letter-spacing: 0.3mm; }
        .code { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: {{ $layout['code_font'] }}pt; line-height: 1.2; margin-bottom: 1mm; }
        .sku { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; }
        .qty { font-size: {{ $layout['font'] + 3 }}pt; font-weight: bold; margin: 0.8mm 0; }
        .muted { color: #333; }
        table { border-collapse: collapse; width: 100%; }
        td { padding: 0; vertical-align: top; }
        td.k { width: 19mm; color: #333; }
        .line { white-space: nowrap; overflow: hidden; }
    </style>
</head>
<body>
@foreach ($pages as $labels)
    <div class="page{{ $loop->last ? '' : ' break' }}">
        @foreach ($labels as $i => $label)
            @php
                $left = ($i % $layout['cols']) * $w;
                $top = intdiv($i, $layout['cols']) * $h;
            @endphp
            <div class="cell" style="left: {{ $left }}mm; top: {{ $top }}mm;">
                <img class="qr" src="{{ $label['qr'] }}" alt="">
                <div class="text">
                    <div class="tag">KOLI {{ $label['sequence'] }} / {{ $label['sequence_total'] }}</div>
                    <div class="code">{{ $label['code'] }}</div>
                    <div class="sku">{{ $label['sku'] }}</div>
                    <div class="line">{{ $label['name'] }}</div>
                    <div class="qty">Isi {{ number_format($label['quantity'], 0, ',', '.') }} {{ $label['unit'] }}</div>
                    <table>
                        @if ($label['inbound'])
                            <tr><td class="k">Penerimaan</td><td>{{ $label['inbound'] }}</td></tr>
                        @endif
                        @if ($label['date'])
                            <tr><td class="k">Tgl masuk</td><td>{{ $label['date'] }}</td></tr>
                        @endif
                        @if ($label['supplier'] !== '')
                            <tr><td class="k">Pemasok</td><td class="line">{{ $label['supplier'] }}</td></tr>
                        @endif
                    </table>
                </div>
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
