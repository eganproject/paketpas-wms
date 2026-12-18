@php
    $r = $report;
    $num = fn ($v) => number_format((float) $v, 0, ',', '.');
    $rupiah = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
    $restock = $r['automation']['restock'] ?? null;
    $planning = $r['automation']['planning'] ?? null;
@endphp
<!DOCTYPE html>
<html lang="id">
<head><meta charset="utf-8"><title>Laporan harian</title></head>
<body style="margin:0;padding:24px;background:#f5f5f4;font-family:Arial,Helvetica,sans-serif;color:#1c1917;">
<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;">
    <p style="margin:0;color:#78716c;font-size:13px;">Laporan harian Paketpas</p>
    <h1 style="margin:4px 0 2px;font-size:20px;">{{ $r['tenant'] }}</h1>
    <p style="margin:0 0 20px;color:#78716c;font-size:13px;">Penjualan {{ $r['day_label'] }} · posisi stok saat laporan dikirim</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-bottom:20px;">
        <tr>
            <td style="padding:12px;background:#fef3c7;border-radius:8px;width:50%;">
                <div style="font-size:12px;color:#78716c;">Omzet</div>
                <div style="font-size:20px;font-weight:bold;">{{ $rupiah($r['sales']['revenue']) }}</div>
            </td>
            <td style="width:8px;"></td>
            <td style="padding:12px;background:#f5f5f4;border-radius:8px;width:50%;">
                <div style="font-size:12px;color:#78716c;">Pesanan</div>
                <div style="font-size:20px;font-weight:bold;">{{ $num($r['sales']['orders'] + $r['sales']['manual_orders']) }}</div>
                <div style="font-size:12px;color:#78716c;">{{ $num($r['sales']['units']) }} unit · {{ $num($r['sales']['cancelled']) }} batal</div>
            </td>
        </tr>
    </table>

    <h2 style="font-size:15px;margin:0 0 8px;">Pesanan</h2>
    <ul style="margin:0 0 20px;padding-left:18px;font-size:14px;line-height:1.6;">
        <li>Dikirim kemarin: <strong>{{ $num($r['shipped']) }}</strong> paket</li>
        <li>Belum dikirim sekarang: <strong>{{ $num($r['open_orders']) }}</strong></li>
        <li style="color:{{ $r['overdue_orders'] > 0 ? '#b91c1c' : 'inherit' }};">Lewat batas kirim: <strong>{{ $num($r['overdue_orders']) }}</strong></li>
    </ul>

    <h2 style="font-size:15px;margin:0 0 8px;">Stok kritis ({{ $num($r['low_stock_count']) }} barang di/di bawah stok minimum)</h2>
    @if ($r['low_stock'])
        <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px;margin-bottom:8px;">
            <tr style="background:#1c1917;color:#fff;"><th align="left">SKU</th><th align="left">Barang</th><th align="right">Stok</th><th align="right">Min</th></tr>
            @foreach ($r['low_stock'] as $p)
                <tr style="border-bottom:1px solid #e7e5e4;"><td style="font-family:monospace;">{{ $p['sku'] }}</td><td>{{ $p['name'] }}</td><td align="right">{{ $num($p['stock']) }}</td><td align="right">{{ $num($p['min_stock']) }}</td></tr>
            @endforeach
        </table>
    @else
        <p style="font-size:14px;margin:0 0 8px;">Tidak ada. 👍</p>
    @endif
    @if ($r['low_materials'] !== null)
        <p style="font-size:13px;margin:0 0 20px;color:#57534e;">Bahan baku di bawah minimum: <strong>{{ $num($r['low_materials']) }}</strong></p>
    @else
        <div style="height:12px;"></div>
    @endif

    @if (! empty($r['forecast']))
        @php($f = $r['forecast'])
        <h2 style="font-size:15px;margin:0 0 8px;">Prediksi stok: pesan hari ini ({{ $num($f['need_count']) }} barang)</h2>
        <p style="font-size:13px;margin:0 0 8px;color:#57534e;">Diramal habis sebelum kiriman pemasok tiba (waktu tunggu {{ $num($f['lead_time_days']) }} hari).{{ $f['soon_count'] > 0 ? ' '.$num($f['soon_count']).' barang lain perlu dipesan minggu ini.' : '' }}</p>
        @if ($f['need'])
            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px;margin-bottom:8px;">
                <tr style="background:#1c1917;color:#fff;"><th align="left">SKU</th><th align="left">Barang</th><th align="left">Perkiraan</th><th align="right">Saran pesan</th></tr>
                @foreach ($f['need'] as $p)
                    <tr style="border-bottom:1px solid #e7e5e4;"><td style="font-family:monospace;">{{ $p['sku'] }}</td><td>{{ $p['name'] }}</td><td>{{ $p['label'] }}</td><td align="right">{{ $num($p['suggested']) }} {{ $p['unit'] }}</td></tr>
                @endforeach
            </table>
        @endif
        <p style="font-size:13px;margin:0 0 20px;color:{{ $f['dead_count'] > 0 ? '#b45309' : '#57534e' }};">
            Stok mati (tidak laku {{ $num($f['dead_days']) }} hari): <strong>{{ $num($f['dead_count']) }} barang</strong>, {{ $num($f['dead_units']) }} unit{{ $f['dead_value'] > 0 ? ', nilai tertahan '.$rupiah($f['dead_value']) : '' }}.
        </p>
    @endif

    <h2 style="font-size:15px;margin:0 0 8px;">Stok karantina</h2>
    <p style="font-size:14px;margin:0 0 8px;color:{{ $r['quarantine_piling'] ? '#b91c1c' : 'inherit' }};">
        {{ $num($r['quarantine_units']) }} unit
        @if ($r['quarantine_piling']) — <strong>menumpuk</strong> (batas {{ $num($r['quarantine_threshold']) }} unit). Selesaikan di menu Stok Karantina: buang, retur pemasok, perbaiki, atau rakit ulang. @endif
    </p>
    @if ($r['quarantine_piling'] && $r['quarantine_top'])
        <ul style="margin:0 0 20px;padding-left:18px;font-size:13px;">
            @foreach ($r['quarantine_top'] as $p)
                <li><span style="font-family:monospace;">{{ $p['sku'] }}</span> {{ $p['name'] }}: {{ $num($p['damaged_stock']) }}</li>
            @endforeach
        </ul>
    @endif

    @if ($restock || $planning)
        <h2 style="font-size:15px;margin:0 0 8px;">Otomatisasi terakhir</h2>
        <ul style="margin:0 0 20px;padding-left:18px;font-size:13px;line-height:1.6;">
            @if ($restock)
                <li>Restock: {{ count($restock['purchase_orders'] ?? []) ? 'draf PO '.implode(', ', $restock['purchase_orders']).' menunggu diperiksa' : 'tidak ada barang yang perlu dipesan' }}.
                    @if (($restock['without_supplier_count'] ?? 0) > 0)
                        {{ $num($restock['without_supplier_count']) }} barang tanpa pemasok langganan: {{ implode(', ', array_slice($restock['without_supplier'] ?? [], 0, 10)) }}{{ $restock['without_supplier_count'] > 10 ? ', …' : '' }}.
                    @endif
                </li>
            @endif
            @if ($planning)
                <li>Produksi: {{ ($planning['production_order'] ?? null) ? 'draf '.$planning['production_order'].' menunggu diperiksa' : 'tidak ada yang perlu diproduksi' }}.
                    @if (! empty($planning['shortages'])) Bahan kurang: {{ implode(', ', $planning['shortages']) }}. @endif
                </li>
            @endif
        </ul>
    @endif

    <p style="margin:24px 0 0;"><a href="{{ $r['app_url'] }}" style="display:inline-block;background:#F5B301;color:#1c1917;text-decoration:none;font-weight:bold;padding:10px 16px;border-radius:8px;">Buka Paketpas</a></p>
    <p style="margin:16px 0 0;font-size:11px;color:#a8a29e;">Email ini dikirim otomatis. Atur jam dan penerimanya di Pengaturan › Pengaturan Modul › Otomatisasi: Laporan Harian.</p>
</div>
</body>
</html>
