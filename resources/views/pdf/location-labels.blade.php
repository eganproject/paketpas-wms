{{--
    Label lokasi rak. Dirender dompdf dengan ukuran label koli atau ukuran
    khusus rak (App\Support\CartonLabelLayout::forLocations()).

    QR: kiri QR berisi kode lokasi (bisa langsung discan ke kolom lokasi di
    form putaway/pindah lokasi), kanan kode besar, zona, dan keterangan.
    Barcode (Code 128): kode besar di atas, barcode selebar label di
    bawahnya, keterangan satu baris paling bawah.
--}}
@php
    $w = $layout['width'];
    $h = $layout['height'];
    $pad = $layout['pad'];
    $qr = min($h - 2 * $pad, $w * 0.45);
    $textLeft = $pad + $qr + 2.5;
    $textWidth = max($w - $textLeft - $pad, 10);
    $sheet = $layout['sheet'];
    $small = $h < 35;
    $pt = 25.4 / 72;
    // Tata letak barcode: kode, barcode, satu baris keterangan.
    $codeLine = ($layout['code_font'] + 8) * 1.2 * $pt;
    $infoLine = $layout['font'] * 1.5 * $pt;
    $barTop = $pad + $codeLine + 1.5;
    $barHeight = max($h - $barTop - $infoLine - $pad - 1, 5);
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
        .text { position: absolute; left: {{ $textLeft }}mm; top: {{ $pad + ($small ? 0.5 : 2) }}mm; width: {{ $textWidth }}mm; font-size: {{ $layout['font'] + 1 }}pt; line-height: 1.3; }
        .tag { font-size: {{ $layout['font'] }}pt; font-weight: bold; letter-spacing: 0.4mm; color: #333; }
        .code { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: {{ $layout['code_font'] + 8 }}pt; line-height: 1.1; margin: {{ $small ? '0.5mm 0 1mm' : '1.5mm 0 2mm' }}; word-wrap: break-word; }
        .muted { color: #333; }
        .b-code { position: absolute; left: {{ $pad }}mm; top: {{ $pad }}mm; width: {{ $w - 2 * $pad }}mm; text-align: center; white-space: nowrap; overflow: hidden;
            font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: {{ $layout['code_font'] + 8 }}pt; line-height: 1.2; }
        .b-bars { position: absolute; left: {{ $pad }}mm; top: {{ $barTop }}mm; width: {{ $w - 2 * $pad }}mm; height: {{ $barHeight }}mm; }
        .b-info { position: absolute; left: {{ $pad }}mm; top: {{ $barTop + $barHeight + 0.6 }}mm; width: {{ $w - 2 * $pad }}mm; text-align: center; white-space: nowrap; overflow: hidden;
            font-size: {{ $layout['font'] }}pt; line-height: 1.5; color: #333; }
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
                @if (! empty($label['barcode']))
                    @php
                        // Kode panjang dikecilkan supaya tetap satu baris (huruf mono ±0,6 × ukuran).
                        $codeFont = min($layout['code_font'] + 8, round(($w - 2 * $pad) / max(mb_strlen($label['code']), 1) / 0.6 / $pt, 1));
                        $info = collect([$label['zone'] ? 'Zona '.$label['zone'] : null, $label['name'] ?: null, $label['warehouse']])->filter()->implode(' · ');
                    @endphp
                    <div class="b-code" style="font-size: {{ $codeFont }}pt;">{{ $label['code'] }}</div>
                    <img class="b-bars" src="{{ $label['barcode'] }}" alt="">
                    <div class="b-info">{{ $info !== '' ? $info : 'LOKASI RAK' }}</div>
                @else
                    <img class="qr" src="{{ $label['qr'] }}" alt="">
                    <div class="text">
                        @unless ($small)<div class="tag">LOKASI RAK</div>@endunless
                        <div class="code">{{ $label['code'] }}</div>
                        @if ($label['zone'])<div>Zona {{ $label['zone'] }}</div>@endif
                        @if ($label['name'])<div class="muted">{{ $label['name'] }}</div>@endif
                        @unless ($small)<div class="muted">{{ $label['type'] }}</div>@endunless
                        @if ($label['warehouse'])<div class="muted">{{ $label['warehouse'] }}</div>@endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
