<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Hr\LeaveBalances;
use App\Models\Employee;
use App\Models\LeaveBalanceAdjustment;
use App\Models\LeaveType;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Saldo cuti per karyawan untuk satu jenis dan satu tahun, plus penyesuaian. */
class LeaveBalanceController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:leaves.balances')];
    }

    public function index(Request $request, LeaveBalances $balances): View
    {
        LeaveType::ensureDefaults();

        $types = LeaveType::query()->where('uses_balance', true)->orderBy('sort')->get();
        $type = $types->firstWhere('id', $request->integer('type')) ?? $types->firstWhere('system_key', LeaveType::SYSTEM_ANNUAL) ?? $types->first();
        $year = $request->integer('year') ?: (int) now()->format('Y');
        $year = max(2000, min(2100, $year));
        $asOf = $year === (int) now()->format('Y') ? CarbonImmutable::today() : CarbonImmutable::create($year, 12, 31);

        $employees = Employee::query()
            ->where('is_active', true)
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('position'), fn ($q) => $q->where('job_position_id', $request->integer('position')))
            ->orderBy('name')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $rows = $type ? $balances->forType(collect($employees->items()), $type, $year, $asOf) : collect();
        $low = $request->input('balance');

        $data = collect($employees->items())->map(fn (Employee $e) => [
            'employee' => $e->only(['id', 'code', 'name', 'position']) + ['joined_at' => $e->joined_at?->format('Y-m-d')],
            'balance' => $rows->get($e->id),
        ])->when($low === 'low', fn ($c) => $c->filter(fn ($r) => ($r['balance']['remaining'] ?? 0) <= 2))
            ->when($low === 'unused', fn ($c) => $c->filter(fn ($r) => ($r['balance']['used'] ?? 0) == 0))
            ->values();

        $employeeId = $request->integer('employee');

        return view('admin.leave-balances.index', [
            'rows' => ['data' => $data, 'meta' => [
                'current_page' => $employees->currentPage(), 'last_page' => $employees->lastPage(), 'per_page' => $employees->perPage(),
                'total' => $employees->total(), 'from' => $employees->firstItem(), 'to' => $employees->lastItem(),
            ]],
            'types' => $types->map(fn (LeaveType $t) => ['id' => $t->id, 'name' => $t->name, 'annual_quota' => $t->annual_quota]),
            'typeId' => $type?->id,
            'year' => $year,
            'positions' => \App\Models\JobPosition::query()->orderBy('name')->get(['id', 'name']),
            'adjustments' => $employeeId && $type ? LeaveBalanceAdjustment::query()
                ->with('creator:id,name')
                ->where('employee_id', $employeeId)->where('leave_type_id', $type->id)->where('year', $year)
                ->latest()->get() : [],
            'policy' => [
                'balance_enabled' => (bool) module_setting('leave.balance_enabled'),
                'eligible_months' => (int) module_setting('leave.eligible_months'),
                'accrual' => module_setting('leave.accrual'),
                'carry_over_max' => (float) module_setting('leave.carry_over_max'),
                'carry_over_expiry_month' => (int) module_setting('leave.carry_over_expiry_month'),
                'collective_deducts' => (bool) module_setting('leave.collective_deducts'),
            ],
        ]);
    }

    public function adjust(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:500'],
            'employee_ids.*' => ['integer', TenantRule::exists('employees', 'id')],
            'leave_type_id' => ['required', 'integer', TenantRule::exists('leave_types', 'id')],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'days' => ['required', 'numeric', 'between:-365,365', 'not_in:0'],
            'kind' => ['required', Rule::in(['manual', 'opening'])],
            'note' => ['required', 'string', 'max:255'],
        ], [
            'days.not_in' => 'Isi jumlah hari selain 0 (negatif untuk mengurangi).',
            'note.required' => 'Tulis alasan penyesuaian.',
        ]);

        foreach ($data['employee_ids'] as $employeeId) {
            LeaveBalanceAdjustment::create([
                'employee_id' => $employeeId,
                'leave_type_id' => $data['leave_type_id'],
                'year' => $data['year'],
                'days' => $data['days'],
                'kind' => $data['kind'],
                'note' => $data['note'],
                'created_by' => $request->user()->id,
            ]);
        }

        return back()->with('success', 'Saldo '.count($data['employee_ids']).' karyawan disesuaikan.');
    }

    public function destroyAdjustment(LeaveBalanceAdjustment $adjustment): RedirectResponse
    {
        if ($adjustment->kind === 'overtime') {
            return back()->with('error', 'Saldo dari lembur dihapus dengan membatalkan pengajuan lemburnya.');
        }

        $adjustment->delete();

        return back()->with('success', 'Penyesuaian dihapus.');
    }
}
