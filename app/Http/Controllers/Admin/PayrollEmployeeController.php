<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeePayroll;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Payroll\PayrollConfig;
use App\Payroll\TaxDefaults;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Profil Gaji Karyawan: gaji pokok/upah harian, status PTKP, kepesertaan
 * BPJS, komponen gaji per karyawan, dan rekening.
 *
 * Data identitas karyawan tetap di menu Karyawan; di sini hanya data gaji.
 */
class PayrollEmployeeController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:payroll.view', only: ['index']),
            new Middleware('can:payroll.manage', only: ['edit', 'update']),
        ];
    }

    public function index(Request $request): View
    {
        $employees = Employee::query()
            ->with(['payroll', 'payrollComponents.component:id,name,kind'])
            ->search($request->string('search')->trim()->value())
            ->when($request->input('profile') === 'missing', fn ($query) => $query->whereDoesntHave('payroll'))
            ->when($request->input('profile') === 'set', fn ($query) => $query->whereHas('payroll'))
            ->when($request->input('status', 'active') !== 'all', fn ($query) => $query->where('is_active', $request->input('status', 'active') === 'active'))
            ->orderBy('name')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'name' => 'name',
                'salary' => fn ($query, $dir) => $query->orderBy(
                    EmployeePayroll::select('base_salary')->whereColumn('employee_payrolls.employee_id', 'employees.id'), $dir
                ),
            ]))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.payroll-employees.index', [
            'employees' => $employees,
            'counts' => [
                'active' => Employee::query()->where('is_active', true)->count(),
                'missing' => Employee::query()->where('is_active', true)->whereDoesntHave('payroll')->count(),
            ],
        ]);
    }

    public function edit(Employee $employee): View
    {
        $employee->load(['payroll', 'payrollComponents']);

        return view('admin.payroll-employees.edit', [
            'employee' => $employee,
            'profile' => $employee->payroll,
            'components' => PayrollComponent::query()->active()->orderBy('sort')->orderBy('name')->get(),
            'assigned' => $employee->payrollComponents->mapWithKeys(fn (EmployeePayrollComponent $row) => [
                $row->payroll_component_id => (float) $row->component_amount,
            ]),
            'options' => [
                'ptkp' => collect(TaxDefaults::PTKP_STATUSES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
                'bases' => collect(EmployeePayroll::BASES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
                'tax_methods' => collect(PayrollConfig::TAX_METHODS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            ],
            'defaultTaxMethod' => PayrollConfig::TAX_METHODS[PayrollConfig::make()->taxMethod(null)],
        ]);
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $data = $request->validate([
            'pay_basis' => ['required', Rule::in(array_keys(EmployeePayroll::BASES))],
            'base_salary' => ['required_if:pay_basis,monthly', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'daily_wage' => ['required_if:pay_basis,daily', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'ptkp_status' => ['required', Rule::in(array_keys(TaxDefaults::PTKP_STATUSES))],
            'tax_number' => ['nullable', 'string', 'max:30', 'regex:/^[0-9.\-\s]+$/'],
            'tax_method' => ['nullable', Rule::in(array_keys(PayrollConfig::TAX_METHODS))],
            'is_taxable' => ['boolean'],
            'bpjs_kesehatan' => ['boolean'],
            'bpjs_kes_extra_members' => ['nullable', 'integer', 'min:0', 'max:10'],
            'bpjs_kes_number' => ['nullable', 'string', 'max:30'],
            'bpjs_ketenagakerjaan' => ['boolean'],
            'bpjs_pension' => ['boolean'],
            'bpjs_tk_number' => ['nullable', 'string', 'max:30'],
            'bank_name' => ['nullable', 'string', 'max:60'],
            'bank_account_number' => ['nullable', 'string', 'max:40', 'regex:/^[0-9\-\s]+$/'],
            'bank_account_name' => ['nullable', 'string', 'max:120'],
            'is_active' => ['boolean'],
            'components' => ['nullable', 'array'],
            'components.*.payroll_component_id' => ['required', 'integer', TenantRule::exists('payroll_components', 'id')],
            'components.*.amount' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ], [
            'base_salary.required_if' => 'Isi gaji pokok sebulan.',
            'daily_wage.required_if' => 'Isi upah per hari.',
            'tax_number.regex' => 'NPWP/NIK hanya angka (boleh titik atau strip).',
            'bank_account_number.regex' => 'Nomor rekening hanya angka.',
        ]);

        DB::transaction(function () use ($employee, $data, $request) {
            EmployeePayroll::query()->updateOrCreate(['employee_id' => $employee->id], [
                'pay_basis' => $data['pay_basis'],
                'base_salary' => $data['base_salary'] ?? 0,
                'daily_wage' => $data['daily_wage'] ?? 0,
                'ptkp_status' => $data['ptkp_status'],
                'tax_number' => $data['tax_number'] ?? null,
                'tax_method' => $data['tax_method'] ?? null,
                'is_taxable' => $request->boolean('is_taxable', true),
                'bpjs_kesehatan' => $request->boolean('bpjs_kesehatan'),
                'bpjs_kes_extra_members' => $data['bpjs_kes_extra_members'] ?? 0,
                'bpjs_kes_number' => $data['bpjs_kes_number'] ?? null,
                'bpjs_ketenagakerjaan' => $request->boolean('bpjs_ketenagakerjaan'),
                'bpjs_pension' => $request->boolean('bpjs_pension'),
                'bpjs_tk_number' => $data['bpjs_tk_number'] ?? null,
                'bank_name' => $data['bank_name'] ?? null,
                'bank_account_number' => $data['bank_account_number'] ?? null,
                'bank_account_name' => $data['bank_account_name'] ?? null,
                'is_active' => $request->boolean('is_active', true),
            ]);

            $rows = collect($data['components'] ?? [])->keyBy('payroll_component_id');
            $employee->payrollComponents()->whereNotIn('payroll_component_id', $rows->keys())->delete();

            foreach ($rows as $componentId => $row) {
                EmployeePayrollComponent::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'payroll_component_id' => $componentId],
                    ['component_amount' => $row['amount']],
                );
            }
        });

        return redirect()->route('admin.payroll-employees.index')
            ->with('success', "Profil gaji {$employee->name} disimpan. Proses gaji draft perlu dihitung ulang supaya ikut berubah.");
    }
}
