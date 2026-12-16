<?php

namespace App\Http\Controllers\Admin;

use App\Hr\ApprovalFlow;
use App\Hr\OvertimeCalculator;
use App\Hr\RequestFactory;
use App\Hr\RequestPresenter;
use App\Http\Controllers\Admin\Concerns\HrRequestIndex;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\OvertimeRequest;
use App\Services\Attendance\AttendanceCalculator;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Lembur: daftar pengajuan dan rekap jam yang dibayar per karyawan
 * (dihitung sama persis dengan proses gaji).
 */
class OvertimeController extends Controller implements HasMiddleware
{
    use HrRequestIndex;

    public static function middleware(): array
    {
        return [
            new Middleware('can:overtimes.view', only: ['index']),
            new Middleware('can:overtimes.create', only: ['store']),
        ];
    }

    public function index(Request $request, RequestPresenter $presenter, AttendanceCalculator $attendance, OvertimeCalculator $overtime): View
    {
        $month = $this->month($request);
        $from = $month;
        $to = $month->endOfMonth()->startOfDay();
        $tab = $request->input('tab') === 'recap' ? 'recap' : 'requests';

        $base = OvertimeRequest::query()
            ->where('date', '>=', $from->format('Y-m-d'))
            ->where('date', '<', $to->addDay()->format('Y-m-d'));
        $this->filterEmployee($base, $request);
        $base->when(in_array($request->input('compensation'), ['paid', 'leave'], true), fn ($q) => $q->where('compensation', $request->input('compensation')));
        $counts = $this->statusCounts($base);
        $approvedMinutes = (int) (clone $base)->reorder()->where('status', ApprovalFlow::APPROVED)
            ->selectRaw('COALESCE(SUM(COALESCE(approved_minutes, planned_minutes)), 0) as total')->value('total');

        $data = [
            'tab' => $tab,
            'counts' => $counts,
            'approvedHours' => round($approvedMinutes / 60, 1),
            'month' => $month->format('Y-m'),
            'employees' => $this->employeeOptions(),
            'positions' => JobPosition::query()->orderBy('name')->get(['id', 'name']),
            'requests' => null,
            'recap' => null,
            'rules' => [
                'require_request' => (bool) module_setting('overtime.require_request'),
                'cap_to_actual' => (bool) module_setting('overtime.cap_to_actual'),
                'min_minutes' => (int) module_setting('overtime.min_minutes'),
                'rounding' => module_setting('overtime.rounding'),
                'max_hours_per_day' => (float) module_setting('overtime.max_hours_per_day'),
            ],
        ];

        if ($tab === 'requests') {
            $page = $this->filterStatus(clone $base, $request)
                ->tap(fn ($q) => Listing::sort($q, $request, [
                    'date' => 'date',
                    'created' => 'created_at',
                    'employee' => fn ($q, $dir) => $q->orderBy(Employee::select('name')->whereColumn('employees.id', 'overtime_requests.employee_id'), $dir),
                ], ['date', 'desc']))
                ->paginate(Listing::perPage($request))
                ->withQueryString();
            $data['requests'] = $this->presentPage($page, 'overtime', $presenter, $request->user());
        } else {
            $search = $request->string('search')->trim()->value();
            $employees = Employee::query()
                ->with('workShift')
                ->where('is_active', true)
                ->search($search)
                ->when($request->filled('position'), fn ($q) => $q->where('job_position_id', $request->integer('position')))
                ->orderBy('name')
                ->paginate(Listing::perPage($request))
                ->withQueryString();
            $list = collect($employees->items());
            $days = $list->isEmpty() ? collect() : $attendance->range($list, $from, $to);
            $paid = $list->isEmpty() ? collect() : $overtime->forPeriod($list, $days, $from, $to);

            $data['recap'] = [
                'data' => $list->map(fn (Employee $e) => [
                    'employee' => $e->only(['id', 'code', 'name', 'position']),
                    'days' => $paid[$e->id]['days'] ?? 0,
                    'workday_hours' => round($paid[$e->id]['workday_hours'] ?? 0, 2),
                    'offday_hours' => round($paid[$e->id]['offday_hours'] ?? 0, 2),
                    'weighted_hours' => round($paid[$e->id]['weighted_hours'] ?? 0, 2),
                    'lines' => $paid[$e->id]['lines'] ?? [],
                ])->values(),
                'meta' => $this->meta($employees),
            ];
        }

        return view('admin.overtimes.index', $data);
    }

    public function store(Request $request, RequestFactory $factory): RedirectResponse
    {
        $request->validate(['employee_id' => ['required', 'integer', TenantRule::exists('employees', 'id')]], ['employee_id.required' => 'Pilih karyawan.']);
        $employee = Employee::query()->findOrFail($request->integer('employee_id'));
        $factory->overtime($request, $employee, $request->user(), byAdmin: true);

        return back()->with('success', "Lembur {$employee->name} tercatat dan disetujui.");
    }
}
