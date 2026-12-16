<!DOCTYPE html>
<html lang="id">
<head><meta charset="utf-8"><title>Pengingat batas kirim</title></head>
<body style="margin:0;padding:24px;background:#f5f5f4;font-family:Arial,Helvetica,sans-serif;color:#1c1917;">
<div style="max-width:640px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;">
    <p style="margin:0;color:#78716c;font-size:13px;">Pengingat batas kirim · {{ $tenant }}</p>
    <h1 style="margin:4px 0 4px;font-size:19px;">Pesanan ini harus dikirim dalam {{ $hours }} jam</h1>
    <p style="margin:0 0 16px;color:#57534e;font-size:13px;">Yang bertanda merah sudah lewat batas kirim marketplace dan berisiko kena penalti.</p>

    @foreach ($groups as $warehouse => $rows)
        @if (count($groups) > 1 || $warehouse !== '-')
            <h2 style="font-size:14px;margin:16px 0 6px;">{{ $warehouse === '-' ? 'Tanpa gudang' : $warehouse }} ({{ count($rows) }})</h2>
        @endif
        <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px;">
            <tr style="background:#1c1917;color:#fff;"><th align="left">Batas kirim</th><th align="left">Resi / Pesanan</th><th align="left">Toko</th></tr>
            @foreach ($rows as $row)
                <tr style="border-bottom:1px solid #e7e5e4;{{ $row['overdue'] ? 'color:#b91c1c;' : '' }}">
                    <td style="white-space:nowrap;"><strong>{{ $row['ship_by'] }}</strong>@if ($row['overdue']) · lewat @endif</td>
                    <td style="font-family:monospace;">{{ $row['tracking'] ?: '-' }}<br><span style="color:#78716c;">{{ $row['order'] }}</span></td>
                    <td>{{ $row['store'] ?: '-' }}</td>
                </tr>
            @endforeach
        </table>
    @endforeach

    <p style="margin:24px 0 0;"><a href="{{ $url }}?deadline=today" style="display:inline-block;background:#F5B301;color:#1c1917;text-decoration:none;font-weight:bold;padding:10px 16px;border-radius:8px;">Buka Pesanan</a></p>
    <p style="margin:16px 0 0;font-size:11px;color:#a8a29e;">Satu resi hanya diingatkan sekali. Atur di Pengaturan › Pengaturan Modul › Otomatisasi: Pengingat Batas Kirim.</p>
</div>
</body>
</html>
