<?php

namespace App\Http\Controllers\Admin;

use App\Access\FieldAccess;
use App\Http\Controllers\Controller;
use App\Models\EmployeePayroll;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Payroll\PayrollConfig;
use App\Payroll\PayrollJournal;
use App\Payroll\PayrollRunner;
use App\Services\TableExport;
use App\Support\Listing;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proses Gaji: satu dokumen per periode, berisi slip gaji tiap karyawan.
 *
 * Draft → (Setujui) → Disetujui → (Tandai dibayar) → Dibayar.
 * Draft bisa dihitung ulang kapan saja (absensi, profil gaji, komponen, dan
 * tarif terbaru). Proses yang disetujui terkunci; "Buka kembali" hanya
 * selama belum dibayar.
 */
class PayrollRunController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly PayrollRunner $runner,
        private readonly PayrollJournal $journal,
    ) {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:payroll.view', only: ['index', 'show', 'export', 'bank', 'bpjs', 'tax', 'slips', 'slip']),
            new Middleware('can:payroll.manage', only: ['store', 'recalculate', 'updatePayslip', 'update', 'destroy']),
            new Middleware('can:payroll.approve', only: ['approve', 'reopen', 'pay']),
            // Semua unduhan berisi nominal gaji: wajib izin data sensitif gaji.
            new Middleware('can:fields.salary', only: ['export', 'bank', 'bpjs', 'tax', 'slips', 'slip']),
        ];
    }

    public function index(Request $request): View
    {
        $runs = PayrollRun::query()
            ->with(['creator:id,name', 'approver:id,name'])
            ->when(array_key_exists((string) $request->input('status'), PayrollRun::STATUSES),
                fn ($query) => $query->where('status', $request->input('status')))
            ->when($request->filled('year'), fn ($query) => $query->where('period', 'like', $request->integer('year').'-%'))
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'period' => 'period',
                'employees' => 'employees_count',
                'net' => 'total_net_pay',
                'status' => 'status',
            ], ['period', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $config = PayrollConfig::make();
        $nextPeriod = $this->suggestedPeriod();
        [$start, $end] = $this->runner->periodRange($nextPeriod, $config);

        return view('admin.payroll.index', [
            'runs' => $runs,
            'years' => PayrollRun::query()->selectRaw('DISTINCT SUBSTR(period, 1, 4) as year')->orderByDesc('year')->pluck('year'),
            'suggestedPeriod' => $nextPeriod,
            'suggestedRange' => ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')],
            'setup' => [
                'employees_with_profile' => EmployeePayroll::query()->where('is_active', true)
                    ->whereHas('employee', fn ($query) => $query->where('is_active', true))->count(),
                'employees_without_profile' => \App\Models\Employee::query()->where('is_active', true)
                    ->whereDoesntHave('payroll')->count(),
            ],
            'config' => $this->configSummary($config),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'notes' => ['nullable', 'string', 'max:500'],
            'thr_date' => ['nullable', 'date'],
        ], [
            'period.date_format' => 'Pilih bulan periode gaji.',
            'thr_date.date' => 'Tanggal hari raya tidak sah.',
        ]);

        if (PayrollRun::query()->where('period', $data['period'])->exists()) {
            throw ValidationException::withMessages(['period' => 'Proses gaji untuk periode ini sudah ada. Buka dan hitung ulang saja.']);
        }

        $run = $this->runner->create($data['period'], $request->user(), $data['notes'] ?? null, $data['thr_date'] ?? null);

        return redirect()->route('admin.payroll.show', $run)
            ->with('success', "Proses gaji {$run->periodLabel()} dibuat untuk {$run->employees_count} karyawan.");
    }

    public function show(Request $request, PayrollRun $payroll): View
    {
        $payslips = $payroll->payslips()
            ->with('lines')
            ->when($request->filled('search'), fn ($query) => $query->where(fn ($q) => $q
                ->whereLike('employee_name', '%'.$request->string('search')->trim().'%')
                ->orWhereLike('employee_code', '%'.$request->string('search')->trim().'%')))
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'name' => 'employee_name',
                'present' => 'present_days',
                'earnings' => 'total_earnings',
                'deductions' => 'total_deductions',
                'pph21' => 'pph21_amount',
                'net' => 'net_pay',
            ], ['name', 'asc']))
            ->get();

        $payroll->load(['creator:id,name', 'approver:id,name', 'payer:id,name']);

        return view('admin.payroll.show', [
            'run' => $payroll,
            'payslips' => $payslips,
            'summary' => [
                'employer_bpjs' => (float) $payroll->payslips()->sum('employer_bpjs'),
                'employee_bpjs' => (float) $payroll->payslips()->sum('employee_bpjs'),
                'pph21_dtp' => (float) $payroll->payslips()->sum('pph21_dtp'),
                'missing_bank' => $payroll->payslips()->whereNull('bank_account_number')->count(),
            ],
            'journal' => [
                'available' => $this->journal->available(),
                'accrual' => FieldAccess::allows($request->user(), 'salary') ? $this->journal->accrualLines($payroll) : [],
            ],
            'periodOpen' => $payroll->period_end->isFuture(),
        ]);
    }

    public function update(Request $request, PayrollRun $payroll): RedirectResponse
    {
        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
            'pay_date' => ['nullable', 'date'],
        ]);

        $payroll->update($data);

        return back()->with('success', 'Keterangan proses gaji disimpan.');
    }

    public function recalculate(PayrollRun $payroll): RedirectResponse
    {
        if (! $payroll->isDraft()) {
            return back()->with('error', 'Proses gaji yang sudah disetujui tidak bisa dihitung ulang. Buka kembali dulu.');
        }

        $this->runner->generate($payroll);

        return back()->with('success', "Gaji {$payroll->periodLabel()} dihitung ulang dari absensi, profil gaji, dan pengaturan terbaru.");
    }

    public function updatePayslip(Request $request, PayrollRun $payroll, Payslip $payslip): RedirectResponse
    {
        abort_unless($payslip->payroll_run_id === $payroll->id, 404);

        if (! $payroll->isDraft()) {
            return back()->with('error', 'Slip gaji yang sudah disetujui tidak bisa diubah.');
        }

        $data = $request->validate([
            'overtime_days' => ['nullable', 'integer', 'min:0', 'max:31'],
            'overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:744'],
            'overtime_holiday_hours' => ['nullable', 'numeric', 'min:0', 'max:744'],
            'is_final_period' => ['boolean'],
            'note' => ['nullable', 'string', 'max:500'],
            'manual_lines' => ['nullable', 'array', 'max:20'],
            'manual_lines.*.kind' => ['required', Rule::in(['earning', 'deduction'])],
            'manual_lines.*.label' => ['required', 'string', 'max:80'],
            'manual_lines.*.amount' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'manual_lines.*.is_taxable' => ['boolean'],
        ], [
            'manual_lines.*.label.required' => 'Isi nama baris.',
            'manual_lines.*.amount.required' => 'Isi nominal.',
        ]);

        if (($data['overtime_hours'] ?? 0) > 0 && ($data['overtime_days'] ?? 0) < 1) {
            throw ValidationException::withMessages(['overtime_days' => 'Isi jumlah hari lembur supaya jam pertama tiap hari dihitung 1,5x.']);
        }

        $payslip->fill([
            'overtime_days' => $data['overtime_days'] ?? 0,
            'overtime_hours' => $data['overtime_hours'] ?? 0,
            'overtime_holiday_hours' => $data['overtime_holiday_hours'] ?? 0,
            'is_final_period' => $request->boolean('is_final_period'),
            'note' => $data['note'] ?? null,
            'manual_lines' => array_values(array_map(fn (array $line) => [
                'kind' => $line['kind'],
                'label' => $line['label'],
                'amount' => (float) $line['amount'],
                'is_taxable' => (bool) ($line['is_taxable'] ?? false),
            ], $data['manual_lines'] ?? [])),
        ])->save();

        $this->runner->recalculate($payslip, $payroll);

        return back()->with('success', "Slip gaji {$payslip->employee_name} dihitung ulang.");
    }

    public function approve(Request $request, PayrollRun $payroll): RedirectResponse
    {
        if (! $payroll->isDraft()) {
            return back()->with('error', 'Proses gaji ini sudah disetujui.');
        }

        if ($payroll->employees_count === 0) {
            return back()->with('error', 'Belum ada slip gaji. Lengkapi profil gaji karyawan lalu hitung ulang.');
        }

        // Hitung sekali lagi supaya yang disetujui sama dengan data terbaru.
        $this->runner->generate($payroll);

        // Gaji bersih minus (mis. potongan absen + BPJS melebihi gaji) tidak
        // bisa ditransfer dan membuat jurnal utang gaji terbalik.
        $negative = $payroll->payslips()->where('net_pay', '<', 0)->orderBy('employee_name')->pluck('employee_name');

        if ($negative->isNotEmpty()) {
            return back()->with('error', 'Gaji bersih minus untuk: '.$negative->take(5)->implode(', ')
                .($negative->count() > 5 ? ' dan '.($negative->count() - 5).' lainnya' : '')
                .'. Periksa absensi, potongan, atau profil gajinya (mis. nonaktifkan bila belum/tidak bekerja periode ini), lalu setujui lagi.');
        }

        DB::transaction(function () use ($payroll, $request) {
            $payroll->update([
                'status' => PayrollRun::APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);

            $this->journal->postAccrual($payroll);
        });

        return back()->with('success', "Gaji {$payroll->periodLabel()} disetujui. Slip gaji sudah bisa diunduh.");
    }

    public function reopen(PayrollRun $payroll): RedirectResponse
    {
        if ($payroll->status !== PayrollRun::APPROVED) {
            return back()->with('error', $payroll->status === PayrollRun::PAID
                ? 'Gaji yang sudah dibayar tidak bisa dibuka kembali.'
                : 'Proses gaji ini masih draft.');
        }

        $later = PayrollRun::query()
            ->where('period', '>', $payroll->period)
            ->where('period', 'like', substr($payroll->period, 0, 4).'-%')
            ->whereIn('status', [PayrollRun::APPROVED, PayrollRun::PAID])
            ->exists();

        if ($later) {
            return back()->with('error', 'Sudah ada gaji bulan berikutnya yang disetujui di tahun yang sama. PPh 21 masa terakhir bergantung pada bulan ini, jadi buka kembali dari bulan terakhir dulu.');
        }

        DB::transaction(function () use ($payroll) {
            $payroll->update(['status' => PayrollRun::DRAFT, 'approved_by' => null, 'approved_at' => null]);
            $this->journal->reverse($payroll, 'accrual');
        });

        return back()->with('success', "Gaji {$payroll->periodLabel()} dibuka kembali sebagai draft.");
    }

    public function pay(Request $request, PayrollRun $payroll): RedirectResponse
    {
        $data = $request->validate(['pay_date' => ['required', 'date']], ['pay_date.required' => 'Isi tanggal gaji ditransfer.']);

        if ($payroll->status !== PayrollRun::APPROVED) {
            return back()->with('error', $payroll->isDraft() ? 'Setujui proses gaji dulu sebelum menandai dibayar.' : 'Gaji ini sudah ditandai dibayar.');
        }

        DB::transaction(function () use ($payroll, $data, $request) {
            $payroll->update([
                'status' => PayrollRun::PAID,
                'pay_date' => $data['pay_date'],
                'paid_by' => $request->user()->id,
                'paid_at' => now(),
            ]);

            $this->journal->postPayment($payroll);
            app(\App\Hr\PayrollClaims::class)->markPaid($payroll);
        });

        return back()->with('success', "Gaji {$payroll->periodLabel()} ditandai sudah dibayar.");
    }

    public function destroy(PayrollRun $payroll): RedirectResponse
    {
        if (! $payroll->isDraft()) {
            return back()->with('error', 'Hanya proses gaji draft yang bisa dihapus.');
        }

        $label = $payroll->periodLabel();
        $payroll->delete();

        return redirect()->route('admin.payroll.index')->with('success', "Proses gaji {$label} dihapus.");
    }

    // ── Unduhan ──────────────────────────────────────────────────────

    public function export(PayrollRun $payroll): StreamedResponse
    {
        $payslips = $payroll->payslips()->with('lines')->orderBy('employee_name')->get();

        // Kolom per komponen pendapatan & potongan yang muncul di periode ini.
        $labels = fn (string $group) => $payslips->flatMap(fn (Payslip $p) => $p->lines->where('group', $group)->pluck('label'))->unique()->values();
        $earnings = $labels('earning');
        $deductions = $labels('deduction');
        $employer = $labels('employer');

        $columns = [['No', 'number'], ['Kode', 'text'], ['Nama', 'text'], ['Jabatan', 'text'], ['PTKP', 'text'],
            ['Hari Kerja', 'number'], ['Hadir', 'number'], ['Tidak Hadir', 'number'], ['Telat (menit)', 'number']];

        foreach ($earnings as $label) {
            $columns[] = [$label, 'sum'];
        }
        $columns[] = ['Total Pendapatan', 'sum'];
        foreach ($deductions as $label) {
            $columns[] = ['Pot. '.$label, 'sum'];
        }
        $columns[] = ['Total Potongan', 'sum'];
        $columns[] = ['Gaji Bersih', 'sum'];
        foreach ($employer as $label) {
            $columns[] = [$label, 'sum'];
        }
        $columns[] = ['Bruto PPh 21', 'sum'];

        $rows = $payslips->values()->map(function (Payslip $p, int $i) use ($earnings, $deductions, $employer) {
            $amount = fn (string $group, string $label) => (float) $p->lines->where('group', $group)->where('label', $label)->sum('line_amount');

            return [
                $i + 1, $p->employee_code, $p->employee_name, $p->position, $p->ptkp_status,
                $p->period_workdays, $p->present_days, $p->absent_days, $p->late_minutes,
                ...$earnings->map(fn ($l) => $amount('earning', $l)),
                $p->total_earnings,
                ...$deductions->map(fn ($l) => $amount('deduction', $l)),
                $p->total_deductions,
                $p->net_pay,
                ...$employer->map(fn ($l) => $amount('employer', $l)),
                $p->gross_pay,
            ];
        });

        return TableExport::make('Rekap Gaji '.$payroll->periodLabel())
            ->note($payroll->code.' · '.PayrollRun::STATUSES[$payroll->status].' · absensi '.$payroll->period_start->format('d/m/Y').' – '.$payroll->period_end->format('d/m/Y'))
            ->sheet('Rekap Gaji', $columns, $rows)
            ->download('rekap-gaji-'.$payroll->period.'.xlsx');
    }

    public function bank(PayrollRun $payroll): StreamedResponse
    {
        $payslips = $payroll->payslips()->orderBy('bank_name')->orderBy('employee_name')->get();

        return TableExport::make('Daftar Transfer Gaji '.$payroll->periodLabel())
            ->note($payroll->code.($payroll->pay_date ? ' · tanggal bayar '.$payroll->pay_date->format('d/m/Y') : ''))
            ->sheet('Transfer', [
                ['No', 'number'], ['Kode', 'text'], ['Nama', 'text'], ['Bank', 'text'],
                ['No. Rekening', 'text'], ['Atas Nama', 'text'], ['Gaji Bersih', 'sum'],
            ], $payslips->values()->map(fn (Payslip $p, int $i) => [
                $i + 1, $p->employee_code, $p->employee_name, $p->bank_name ?: '(belum diisi)',
                $p->bank_account_number, $p->bank_account_name ?: $p->employee_name, $p->net_pay,
            ]))
            ->download('transfer-gaji-'.$payroll->period.'.xlsx');
    }

    public function bpjs(PayrollRun $payroll): StreamedResponse
    {
        $payslips = $payroll->payslips()->with('lines')->orderBy('employee_name')->get();
        $codes = [
            'bpjs_base' => 'Dasar Upah', 'bpjs_kes_company' => 'Kes Perusahaan', 'bpjs_kes_employee' => 'Kes Karyawan',
            'bpjs_kes_family' => 'Kes Keluarga Tambahan', 'jht_company' => 'JHT Perusahaan', 'jht_employee' => 'JHT Karyawan',
            'jkk_company' => 'JKK', 'jkm_company' => 'JKM', 'jp_company' => 'JP Perusahaan', 'jp_employee' => 'JP Karyawan',
        ];

        $columns = [['No', 'number'], ['Kode', 'text'], ['Nama', 'text']];
        foreach ($codes as $code => $label) {
            $columns[] = [$label, $code === 'bpjs_base' ? 'number' : 'sum'];
        }
        $columns[] = ['Total Iuran', 'sum'];

        return TableExport::make('Rekap Iuran BPJS '.$payroll->periodLabel())
            ->note($payroll->code)
            ->sheet('BPJS', $columns, $payslips->values()->map(function (Payslip $p, int $i) use ($codes) {
                $values = collect(array_keys($codes))->map(fn ($code) => (float) $p->lines->firstWhere('code', $code)?->line_amount);

                return [$i + 1, $p->employee_code, $p->employee_name, ...$values, $p->employer_bpjs + $p->employee_bpjs];
            }))
            ->download('bpjs-'.$payroll->period.'.xlsx');
    }

    public function tax(PayrollRun $payroll): StreamedResponse
    {
        $payslips = $payroll->payslips()->orderBy('employee_name')->get();

        return TableExport::make('Rekap PPh 21 '.$payroll->periodLabel())
            ->note($payroll->code.' · untuk pengisian bukti potong (BPMP) di Coretax')
            ->sheet('PPh 21', [
                ['No', 'number'], ['Kode', 'text'], ['Nama', 'text'], ['NPWP/NIK', 'text'], ['Status PTKP', 'text'],
                ['Kategori TER', 'text'], ['Metode', 'text'], ['Masa Terakhir', 'text'], ['Penghasilan Bruto', 'sum'],
                ['Tarif TER (%)', 'number'], ['PPh 21', 'sum'], ['PPh 21 DTP', 'sum'],
            ], $payslips->values()->map(fn (Payslip $p, int $i) => [
                $i + 1, $p->employee_code, $p->employee_name, $p->tax_number, $p->ptkp_status,
                $p->ter_category, PayrollConfig::TAX_METHODS[$p->tax_method] ?? $p->tax_method,
                $p->is_final_period ? 'Ya' : 'Tidak', $p->gross_pay, $p->ter_rate, $p->pph21_amount, $p->pph21_dtp,
            ]))
            ->download('pph21-'.$payroll->period.'.xlsx');
    }

    /** Semua slip satu periode dalam satu PDF. */
    public function slips(PayrollRun $payroll): Response
    {
        $payslips = $payroll->payslips()->with('lines')->orderBy('employee_name')->get();

        return $this->pdf($payroll, $payslips, 'slip-gaji-'.$payroll->period.'.pdf');
    }

    public function slip(PayrollRun $payroll, Payslip $payslip): Response
    {
        abort_unless($payslip->payroll_run_id === $payroll->id, 404);
        $payslip->load('lines');

        return $this->pdf($payroll, collect([$payslip]), 'slip-gaji-'.$payroll->period.'-'.$payslip->employee_code.'.pdf');
    }

    private function pdf(PayrollRun $payroll, $payslips, string $filename): Response
    {
        return Pdf::loadView('pdf.payslips', [
            'run' => $payroll,
            'payslips' => $payslips,
            'company' => \App\Models\Tenant::query()->whereKey(\App\Tenancy\TenantContext::current()->id())->value('name') ?? config('app.name'),
            'note' => PayrollConfig::make()->string('payroll.slip_note'),
            'draft' => $payroll->isDraft(),
        ])->setPaper('a5', 'portrait')->stream($filename);
    }

    // ── Bantuan ──────────────────────────────────────────────────────

    private function suggestedPeriod(): string
    {
        $latest = PayrollRun::query()->max('period');

        return $latest
            ? \Carbon\CarbonImmutable::parse($latest.'-01')->addMonthNoOverflow()->format('Y-m')
            : now()->format('Y-m');
    }

    /** @return array<string, mixed> */
    private function configSummary(PayrollConfig $config): array
    {
        return [
            'bpjs_kesehatan' => $config->bool('payroll.bpjs_kesehatan'),
            'bpjs_ketenagakerjaan' => $config->bool('payroll.bpjs_ketenagakerjaan'),
            'programs' => collect(['jht' => 'JHT', 'jkk' => 'JKK', 'jkm' => 'JKM', 'jp' => 'JP'])
                ->filter(fn ($label, $key) => $config->tk($key))->values(),
            'pph21' => $config->bool('payroll.pph21'),
            'pph21_method' => PayrollConfig::TAX_METHODS[$config->taxMethod(null)],
            'pph21_dtp' => $config->bool('payroll.pph21_dtp'),
            'absence_deduction' => PayrollConfig::ABSENCE_MODES[$config->string('payroll.absence_deduction')] ?? null,
            'late_deduction' => PayrollConfig::LATE_MODES[$config->string('payroll.late_deduction')] ?? null,
            'use_cutoff' => $config->bool('payroll.use_cutoff'),
            'cutoff_day' => (int) $config->get('payroll.cutoff_day'),
            'overtime' => $config->bool('payroll.overtime'),
        ];
    }
}
