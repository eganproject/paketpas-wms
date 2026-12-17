{{--
    Label QR lokasi rak. Dirender dompdf dengan ukuran yang sama seperti label
    koli (App\Support\CartonLabelLayout). Kiri: QR berisi kode lokasi (bisa
    langsung discan ke kolom lokasi di form putaway/pindah lokasi). Kanan:
    kode lokasi besar supaya terbaca dari jauh, zona, dan keterangan.
--}}
@php
    $w = $layout['width'];
    $h = $layout['height'];
    $pad = $layout['pad'];
    $qr = min($h - 2 * $pad, $w * 0.45);
    $textLeft = $pad + $qr + 2.5;
    $textWidth = max($w - $textLeft - $pad, 10);
    $sheet = $layout['sheet'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Label Lokasi Rak</title>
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
        .text { position: absolute; left: {{ $textLeft }}mm; top: {{ $pad + 2 }}mm; width: {{ $textWidth }}mm; font-size: {{ $layout['font'] + 1 }}pt; line-height: 1.3; }
        .tag { font-size: {{ $layout['font'] }}pt; font-weight: bold; letter-spacing: 0.4mm; color: #333; }
        .code { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: {{ $layout['code_font'] + 8 }}pt; line-height: 1.1; margin: 1.5mm 0 2mm; word-wrap: break-word; }
        .muted { color: #333; }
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
                    <div class="tag">LOKASI RAK</div>
                    <div class="code">{{ $label['code'] }}</div>
                    @if ($label['zone'])<div>Zona {{ $label['zone'] }}</div>@endif
                    @if ($label['name'])<div class="muted">{{ $label['name'] }}</div>@endif
                    <div class="muted">{{ $label['type'] }}</div>
                    @if ($label['warehouse'])<div class="muted">{{ $label['warehouse'] }}</div>@endif
                </div>
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
