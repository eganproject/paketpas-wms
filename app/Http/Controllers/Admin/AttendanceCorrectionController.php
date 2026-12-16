<?php

namespace App\Http\Controllers\Admin;

use App\Hr\RequestFactory;
use App\Hr\RequestPresenter;
use App\Http\Controllers\Admin\Concerns\HrRequestIndex;
use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/** Koreksi absen: daftar, dan catat atas nama karyawan. */
class AttendanceCorrectionController extends Controller implements HasMiddleware
{
    use HrRequestIndex;

    public static function middleware(): array
    {
        return [
            new Middleware('can:corrections.view', only: ['index']),
            new Middleware('can:corrections.create', only: ['store']),
        ];
    }

    public function index(Request $request, RequestPresenter $presenter): View
    {
        $month = $this->month($request);
        $base = AttendanceCorrection::query()
            ->where('date', '>=', $month->format('Y-m-d'))
            ->where('date', '<', $month->addMonth()->format('Y-m-d'));
        $this->filterEmployee($base, $request);
        $counts = $this->statusCounts($base);

        $page = $this->filterStatus(clone $base, $request)
            ->tap(fn ($q) => Listing::sort($q, $request, [
                'date' => 'date',
                'created' => 'created_at',
                'employee' => fn ($q, $dir) => $q->orderBy(Employee::select('name')->whereColumn('employees.id', 'attendance_corrections.employee_id'), $dir),
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.attendance-corrections.index', [
            'corrections' => $this->presentPage($page, 'correction', $presenter, $request->user()),
            'counts' => $counts,
            'month' => $month->format('Y-m'),
            'employees' => $this->employeeOptions(),
            'positions' => JobPosition::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, RequestFactory $factory): RedirectResponse
    {
        $request->validate(['employee_id' => ['required', 'integer', TenantRule::exists('employees', 'id')]], ['employee_id.required' => 'Pilih karyawan.']);
        $employee = Employee::query()->findOrFail($request->integer('employee_id'));
        $factory->correction($request, $employee, $request->user(), byAdmin: true);

        return back()->with('success', "Koreksi absen {$employee->name} tercatat dan langsung berlaku.");
    }
}
