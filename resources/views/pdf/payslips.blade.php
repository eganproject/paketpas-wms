@php
    use App\Payroll\PayslipCalculator as Calc;
    $rp = fn ($value) => 'Rp'.number_format((float) $value, 0, ',', '.');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Slip Gaji {{ $run->periodLabel() }}</title>
    <style>
        @page { margin: 22px 26px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1f2937; }
        h1 { font-size: 14px; margin: 0; letter-spacing: .5px; }
        .muted { color: #6b7280; }
        table { width: 100%; border-collapse: collapse; }
        .lines td { padding: 3px 2px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
        .section { margin-top: 10px; font-weight: bold; font-size: 10px; border-bottom: 1px solid #1f2937; padding-bottom: 2px; }
        .right { text-align: right; }
        .total td { font-weight: bold; border-top: 1px solid #94a3b8; padding-top: 4px; }
        .net { margin-top: 10px; background: #fef3c7; padding: 8px; font-size: 12px; font-weight: bold; }
        .note { font-size: 8px; color: #6b7280; }
        .draft { color: #b91c1c; font-weight: bold; }
        .page-break { page-break-after: always; }
    </style>
</head>
<body>
@foreach ($payslips as $payslip)
    @php
        $group = fn (string $name) => $payslip->lines->where('group', $name);
        $info = $payslip->lines->where('group', Calc::INFO)->keyBy('code');
    @endphp
    <table>
        <tr>
            <td style="vertical-align: top;">
                <h1>SLIP GAJI</h1>
                <span class="muted">{{ $company }}</span>
                @if ($draft)<br><span class="draft">DRAFT · belum disetujui</span>@endif
            </td>
            <td class="right" style="vertical-align: top;">
                <strong>{{ $run->periodLabel() }}</strong><br>
                <span class="muted">{{ $run->code }}</span><br>
                <span class="muted">Absensi {{ $run->period_start->format('d/m/Y') }} – {{ $run->period_end->format('d/m/Y') }}</span>
            </td>
        </tr>
    </table>

    <table style="margin-top: 8px;">
        <tr>
            <td style="width: 55%;">
                <strong>{{ $payslip->employee_name }}</strong> <span class="muted">({{ $payslip->employee_code }})</span><br>
                {{ $payslip->position ?: '-' }}<br>
                PTKP {{ $payslip->ptkp_status }}@if ($payslip->tax_number) · NPWP/NIK {{ $payslip->tax_number }}@endif
            </td>
            <td class="right">
                Hari kerja {{ $payslip->period_workdays }} · Hadir {{ $payslip->present_days }}<br>
                Tidak hadir {{ $payslip->absent_days }} · Izin {{ $payslip->permission_days }} · Sakit {{ $payslip->sick_days }} · Cuti {{ $payslip->leave_days }}<br>
                Telat {{ $payslip->late_count }}x ({{ $payslip->late_minutes }} mnt)
            </td>
        </tr>
    </table>

    <div class="section">Pendapatan</div>
    <table class="lines">
        @foreach ($group(Calc::EARNING) as $line)
            <tr><td>{{ $line->label }}@if ($line->note)<br><span class="note">{{ $line->note }}</span>@endif</td><td class="right">{{ $rp($line->line_amount) }}</td></tr>
        @endforeach
        <tr class="total"><td>Total pendapatan</td><td class="right">{{ $rp($payslip->total_earnings) }}</td></tr>
    </table>

    <div class="section">Potongan</div>
    <table class="lines">
        @forelse ($group(Calc::DEDUCTION) as $line)
            <tr><td>{{ $line->label }}@if ($line->note)<br><span class="note">{{ $line->note }}</span>@endif</td><td class="right">{{ $rp($line->line_amount) }}</td></tr>
        @empty
            <tr><td class="muted">Tidak ada potongan</td><td></td></tr>
        @endforelse
        <tr class="total"><td>Total potongan</td><td class="right">{{ $rp($payslip->total_deductions) }}</td></tr>
    </table>

    <table class="net"><tr><td>GAJI BERSIH (TAKE HOME PAY)</td><td class="right">{{ $rp($payslip->net_pay) }}</td></tr></table>
    @if ($payslip->bank_account_number)
        <p class="muted">Ditransfer ke {{ $payslip->bank_name }} {{ $payslip->bank_account_number }} a.n. {{ $payslip->bank_account_name ?: $payslip->employee_name }}@if ($run->pay_date) pada {{ $run->pay_date->translatedFormat('j F Y') }}@endif</p>
    @endif

    @if ($group(Calc::EMPLOYER)->isNotEmpty())
        <div class="section">Dibayar perusahaan (tidak memotong gaji)</div>
        <table class="lines">
            @foreach ($group(Calc::EMPLOYER) as $line)
                <tr><td>{{ $line->label }}</td><td class="right">{{ $rp($line->line_amount) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if ($info->isNotEmpty())
        <p class="note" style="margin-top: 8px;">
            @if ($info->has('tax_gross'))Bruto PPh 21: {{ $rp($info['tax_gross']->line_amount) }}.@endif
            @if ($info->has('ter')) {{ $info['ter']->label }}: {{ $info['ter']->note }}.@endif
            @if ($info->has('annual_tax')) Masa pajak terakhir: PPh 21 setahun {{ $rp($info['annual_tax']->line_amount) }} (PKP {{ $rp($info['annual_pkp']->line_amount) }}) dikurangi yang sudah dipotong {{ $rp($info['annual_withheld']->line_amount) }}.@endif
            @if ($info->has('bpjs_base')) Dasar upah BPJS: {{ $rp($info['bpjs_base']->line_amount) }}.@endif
        </p>
    @endif
    @if ($payslip->note)<p class="note">Catatan: {{ $payslip->note }}</p>@endif
    @if ($note)<p class="note">{{ $note }}</p>@endif

    @if (! $loop->last)<div class="page-break"></div>@endif
@endforeach
</body>
</html>
