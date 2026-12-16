<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\HrRequestIndex;
use App\Http\Controllers\Controller;
use App\Hr\ApprovalFlow;
use App\Hr\RequestFactory;
use App\Hr\RequestPresenter;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/** Kasbon & pinjaman karyawan beserta jadwal cicilannya. */
class EmployeeLoanController extends Controller implements HasMiddleware
{
    use HrRequestIndex;

    public static function middleware(): array
    {
        return [
            new Middleware('can:loans.view', only: ['index', 'show']),
            new Middleware('can:loans.manage', except: ['index', 'show']),
        ];
    }

    public function index(Request $request, RequestPresenter $presenter): View
    {
        $base = EmployeeLoan::query()
            ->when(in_array($request->input('kind'), array_keys(EmployeeLoan::KINDS), true), fn ($q) => $q->where('kind', $request->input('kind')));
        $this->filterEmployee($base, $request);
        $counts = $this->statusCounts($base);

        $page = $this->filterStatus(clone $base, $request, [EmployeeLoan::PAID_OFF])
            ->tap(fn ($q) => Listing::sort($q, $request, [
                'created' => 'created_at',
                'principal' => 'principal',
                'employee' => fn ($q, $dir) => $q->orderBy(Employee::select('name')->whereColumn('employees.id', 'employee_loans.employee_id'), $dir),
            ], ['created', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $ids = collect($page->items())->pluck('id');
        $progress = EmployeeLoanInstallment::query()->whereIn('employee_loan_id', $ids)
            ->groupBy('employee_loan_id')
            ->selectRaw('employee_loan_id, SUM(CASE WHEN paid_at IS NULL THEN amount ELSE 0 END) as remaining, SUM(CASE WHEN paid_at IS NULL THEN 0 ELSE 1 END) as paid_count')
            ->get()->keyBy('employee_loan_id');

        $rows = $this->presentPage($page, 'loan', $presenter, $request->user());
        $rows['data'] = array_map(fn (array $row) => $row + [
            'remaining' => isset($progress[$row['id']]) ? (float) $progress[$row['id']]->remaining : null,
            'paid_count' => isset($progress[$row['id']]) ? (int) $progress[$row['id']]->paid_count : 0,
        ], $rows['data']);

        return view('admin.employee-loans.index', [
            'loans' => $rows,
            'counts' => $counts,
            'outstanding' => (float) EmployeeLoanInstallment::query()->whereNull('paid_at')
                ->whereHas('loan', fn ($q) => $q->where('status', ApprovalFlow::APPROVED))->sum('amount'),
            'employees' => $this->employeeOptions(),
            'positions' => \App\Models\JobPosition::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Request $request, EmployeeLoan $employeeLoan, RequestPresenter $presenter): View
    {
        return view('admin.employee-loans.show', [
            'loan' => $employeeLoan->load(['employee:id,code,name,position', 'schedule.payrollRun:id,code,period']),
            'request' => $presenter->one($presenter->hydrate(collect([(object) ['request_type' => 'loan', 'id' => $employeeLoan->id]]))->first(), $request->user()),
        ]);
    }

    public function store(Request $request, RequestFactory $factory): RedirectResponse
    {
        $request->validate(['employee_id' => ['required', 'integer', TenantRule::exists('employees', 'id')]], ['employee_id.required' => 'Pilih karyawan.']);
        $employee = Employee::query()->findOrFail($request->integer('employee_id'));
        $loan = $factory->loan($request, $employee, $request->user(), byAdmin: true);

        return back()->with('success', "{$loan->code} {$employee->name} tercatat; cicilan otomatis dipotong dari gaji.");
    }

    /** Catat cicilan yang dibayar tunai (di luar gaji). */
    public function payInstallment(Request $request, EmployeeLoan $employeeLoan, EmployeeLoanInstallment $installment): RedirectResponse
    {
        abort_unless($installment->employee_loan_id === $employeeLoan->id, 404);

        if ($installment->paid_at || $installment->payroll_run_id) {
            return back()->with('error', 'Cicilan ini sudah dibayar atau sudah masuk proses gaji.');
        }

        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $installment->forceFill(['paid_at' => now(), 'paid_via' => 'manual', 'note' => $data['note'] ?? 'Dibayar tunai'])->save();
        $installment->setRelation('loan', $employeeLoan);
        app(\App\Hr\HrJournal::class)->installment($installment);
        $employeeLoan->refreshPaidOff();

        return back()->with('success', "Cicilan ke-{$installment->number} {$employeeLoan->code} dicatat lunas.");
    }
}
