<?php

namespace App\Http\Controllers\Admin;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Hr\ApprovalFlow;
use App\Hr\LeaveBalances;
use App\Hr\RequestFactory;
use App\Hr\RequestPresenter;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\ReimbursementType;
use App\Models\WorkShift;
use App\Payroll\PayrollConfig;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\ScheduleResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Pengajuan Saya: halaman mandiri karyawan (akun yang terhubung ke data
 * karyawan). Tidak butuh izin apa pun selain gerbang 'hr-requests.self-service'
 * (modul Absensi aktif + setelan hr.self_service menyala).
 *
 * Atasan juga memutus pengajuan bawahannya dari sini.
 */
class SelfServiceController extends Controller
{
    public const KINDS = ['leave', 'overtime', 'correction', 'shift_change', 'reimbursement', 'loan'];

    public function __construct(private readonly RequestPresenter $presenter)
    {
    }

    public function index(Request $request, AttendanceCalculator $attendance, LeaveBalances $balances): View
    {
        $user = $request->user();
        $employee = $user->employee()->with(['supervisor:id,name', 'workShift'])->first();
        $claims = ModuleAccess::active(ModuleAccess::HR_CLAIMS);
        $payroll = ModuleAccess::active(ModuleAccess::PAYROLL) && module_setting('hr.payslip_self_service');

        $data = [
            'employee' => $employee ? $employee->only(['id', 'code', 'name', 'position']) + [
                'supervisor' => $employee->supervisor?->name,
                'joined_at' => $employee->joined_at?->format('Y-m-d'),
            ] : null,
            'approvals' => $this->presenter->present($this->presenter->awaiting($user, null, 100), $user),
            'features' => [
                'claims' => $claims,
                'payslips' => $payroll,
                'correction_max_days' => (int) module_setting('hr.correction_max_days'),
                'overtime_max_hours' => (float) module_setting('overtime.max_hours_per_day'),
            ],
        ];

        if (! $employee) {
            return view('admin.self-service.index', $data + ['today' => null, 'schedule' => [], 'balances' => [], 'requests' => ['data' => [], 'meta' => null],
                'leaveTypes' => [], 'shifts' => [], 'reimbursementTypes' => [], 'payslips' => []]);
        }

        LeaveType::ensureDefaults();
        $today = CarbonImmutable::today();
        $day = $attendance->range(collect([$employee]), $today, $today)->get($employee->id)?->first();
        $resolver = new ScheduleResolver(collect([$employee]), $today, $today->addDays(6));
        $year = (int) $today->format('Y');

        $types = $request->input('type');
        $kinds = in_array($types, RequestPresenter::availableTypes(), true) ? [$types] : RequestPresenter::availableTypes();
        $status = in_array($request->input('status'), [ApprovalFlow::PENDING, ApprovalFlow::APPROVED, ApprovalFlow::REJECTED, ApprovalFlow::CANCELLED], true)
            ? $request->input('status') : null;
        $page = $this->presenter->union($kinds, fn (Builder $q) => $q->where('employee_id', $employee->id)->when($status, fn ($q) => $q->where('status', $status)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(15)->withQueryString();

        return view('admin.self-service.index', $data + [
            'today' => $day?->toArray(),
            'schedule' => collect(CarbonPeriod::create($today, $today->addDays(6)))->map(function ($date) use ($resolver, $employee) {
                $date = CarbonImmutable::parse($date);
                $shift = $resolver->resolve($employee, $date)['shift'];

                return ['date' => $date->format('Y-m-d'), 'label' => $date->translatedFormat('D, j M'), 'shift' => $shift ? $shift->name.' '.$shift->timeRange() : null];
            })->values(),
            'balances' => LeaveType::query()->active()->where('uses_balance', true)->orderBy('sort')->get()
                ->map(fn (LeaveType $type) => ['type' => $type->only(['id', 'name'])] + $balances->one($employee, $type, $year))
                ->values(),
            'requests' => [
                'data' => $this->presenter->present($this->presenter->hydrate($page->items()), $user),
                'meta' => [
                    'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                    'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
                ],
            ],
            'leaveTypes' => LeaveType::query()->active()->orderBy('sort')
                ->get(['id', 'name', 'category', 'uses_balance', 'allow_half_day', 'requires_attachment', 'max_days_per_request', 'min_notice_days']),
            'shifts' => WorkShift::query()->where('is_active', true)->orderBy('start_time')->get(['id', 'name', 'start_time', 'end_time']),
            'reimbursementTypes' => $claims ? tap(ReimbursementType::query(), fn () => ReimbursementType::ensureDefaults())
                ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'per_claim_limit', 'annual_limit', 'requires_receipt']) : [],
            // Gaji bersih dikirim sebagai take_home: data milik karyawan itu
            // sendiri, jadi tidak ikut disaring izin fields.salary.
            'payslips' => $payroll ? Payslip::query()
                ->where('employee_id', $employee->id)
                ->whereHas('run', fn ($q) => $q->whereIn('status', [PayrollRun::APPROVED, PayrollRun::PAID]))
                ->with('run:id,code,period,status,pay_date')
                ->latest('id')->limit(12)->get()
                ->map(fn (Payslip $p) => [
                    'id' => $p->id,
                    'period' => $p->run?->period,
                    'status' => $p->run?->status,
                    'take_home' => (float) $p->net_pay,
                    'pdf_url' => '/admin/self-service/payslips/'.$p->id.'/pdf',
                ])->values() : [],
        ]);
    }

    public function store(Request $request, string $kind, RequestFactory $factory): RedirectResponse
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        abort_unless((bool) module_setting('hr.self_service'), 403, 'Pengajuan mandiri dimatikan. Minta admin mencatatnya.');
        abort_unless(in_array($kind, RequestPresenter::availableTypes(), true), 403, 'Modul ini tidak aktif.');

        $employee = $this->employee($request);
        $method = match ($kind) {
            'shift_change' => 'shiftChange',
            default => $kind,
        };
        $model = $factory->{$method}($request, $employee, $request->user(), false);

        return back()->with('success', $model->isApproved()
            ? ApprovalFlow::TYPES[$kind].' tercatat dan langsung disetujui.'
            : ApprovalFlow::TYPES[$kind].' diajukan. Kamu akan melihat statusnya di daftar pengajuan.');
    }

    public function payslip(Request $request, Payslip $payslip): Response
    {
        $employee = $this->employee($request);
        abort_unless(ModuleAccess::active(ModuleAccess::PAYROLL) && module_setting('hr.payslip_self_service'), 403);
        abort_unless($payslip->employee_id === $employee->id, 404);

        $run = $payslip->run()->firstOrFail();
        abort_unless(in_array($run->status, [PayrollRun::APPROVED, PayrollRun::PAID], true), 404);

        return Pdf::loadView('pdf.payslips', [
            'run' => $run,
            'payslips' => collect([$payslip->load('lines')]),
            'company' => \App\Models\Tenant::query()->whereKey(\App\Tenancy\TenantContext::current()->id())->value('name') ?? config('app.name'),
            'note' => PayrollConfig::make()->string('payroll.slip_note'),
            'draft' => false,
        ])->setPaper('a5', 'portrait')->stream('slip-gaji-'.$run->period.'.pdf');
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()->employee;
        abort_unless($employee !== null, 403, 'Akunmu belum terhubung ke data karyawan. Minta admin menghubungkannya di menu Karyawan.');

        return $employee;
    }
}
