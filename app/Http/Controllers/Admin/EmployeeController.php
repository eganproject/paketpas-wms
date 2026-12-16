<?php

namespace App\Http\Controllers\Admin;

use App\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmployeeController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:employees.view', only: ['index']),
            new Middleware('can:employees.create', only: ['create', 'store']),
            new Middleware('can:employees.update', only: ['edit', 'update']),
            new Middleware('can:employees.delete', only: ['destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $employees = Employee::query()
            ->with(['user:id,email', 'workShift', 'supervisor:id,name', 'shiftPattern:id,name'])
            ->when(array_key_exists((string) $request->input('employment'), Employee::EMPLOYMENT_STATUSES),
                fn ($query) => $query->where('employment_status', $request->input('employment')))
            ->when($request->input('contract') === 'ending', fn ($query) => $query->whereNotNull('contract_end_date')
                ->whereDate('contract_end_date', '<=', now()->addDays(30)->toDateString()))
            ->when($request->filled('position'), fn ($query) => $query->where('job_position_id', $request->integer('position')))
            ->search($request->string('search')->trim()->value())
            ->when(array_key_exists((string) $request->input('method'), Employee::METHODS),
                fn ($query) => $query->where('attendance_method', $request->input('method')))
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->input('status') === 'active'))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'name' => 'name',
                'method' => 'attendance_method',
                'shift' => fn ($query, $dir) => $query->orderBy(
                    WorkShift::select('name')->whereColumn('work_shifts.id', 'employees.work_shift_id'), $dir
                ),
                'pin' => 'machine_pin',
                'status' => 'is_active',
            ]))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $positions = JobPosition::orderBy('name')->get(['id', 'name']);

        $employmentStatuses = Employee::EMPLOYMENT_STATUSES;

        return view('admin.employees.index', compact('employees', 'positions', 'employmentStatuses'));
    }

    public function create(): View
    {
        return view('admin.employees.create', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $employee = Employee::create($this->validated($request, null) + ['code' => Employee::nextCode()]);

        return redirect()
            ->route('admin.employees.index')
            ->with('success', "Karyawan {$employee->name} berhasil ditambahkan.".$this->syncAccountRole($request, $employee));
    }

    public function edit(Employee $employee): View
    {
        return view('admin.employees.edit', $this->formData($employee));
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $employee->update($this->validated($request, $employee));

        return redirect()
            ->route('admin.employees.index')
            ->with('success', "Karyawan {$employee->name} berhasil diperbarui.".$this->syncAccountRole($request, $employee));
    }

    public function destroy(Employee $employee): RedirectResponse
    {
        if ($employee->punches()->exists() || $employee->leaves()->exists()) {
            return back()->with('error', 'Karyawan ini sudah punya riwayat absensi. Nonaktifkan saja supaya riwayatnya tetap ada.');
        }

        if ($employee->payslips()->exists()) {
            return back()->with('error', 'Karyawan ini sudah punya slip gaji. Nonaktifkan saja supaya riwayat gajinya tetap ada.');
        }

        $employee->delete();

        return redirect()
            ->route('admin.employees.index')
            ->with('success', 'Karyawan berhasil dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request, ?Employee $employee): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'job_position_id' => ['nullable', 'integer', TenantRule::exists('job_positions', 'id')],
            'phone' => ['nullable', 'string', 'max:30'],
            'attendance_method' => ['required', Rule::in(array_keys(Employee::METHODS))],
            'machine_pin' => [
                Rule::requiredIf($request->input('attendance_method') === Employee::METHOD_MACHINE),
                'nullable', 'string', 'max:20', 'regex:/^[0-9A-Za-z]+$/',
                TenantRule::unique('employees', 'machine_pin')->ignore($employee),
            ],
            'user_id' => [
                Rule::requiredIf($request->input('attendance_method') === Employee::METHOD_PHONE),
                'nullable', 'integer', TenantRule::exists('users', 'id'),
                TenantRule::unique('employees', 'user_id')->ignore($employee),
            ],
            'work_shift_id' => ['nullable', 'integer', TenantRule::exists('work_shifts', 'id')],
            'joined_at' => ['nullable', 'date'],
            'is_active' => ['boolean'],
            'supervisor_id' => ['nullable', 'integer', TenantRule::exists('employees', 'id'), Rule::notIn(array_filter([$employee?->id]))],
            'shift_pattern_id' => ['nullable', 'integer', TenantRule::exists('shift_patterns', 'id')],
            'pattern_start_date' => ['nullable', 'required_with:shift_pattern_id', 'date'],
            'employment_status' => ['nullable', Rule::in(array_keys(Employee::EMPLOYMENT_STATUSES))],
            'contract_end_date' => ['nullable', 'date'],
        ], [
            'supervisor_id.not_in' => 'Karyawan tidak bisa menjadi atasannya sendiri.',
            'pattern_start_date.required_with' => 'Isi tanggal hari pertama pola shift.',
            'machine_pin.required' => 'PIN mesin wajib diisi untuk karyawan yang absen lewat mesin.',
            'machine_pin.unique' => 'PIN mesin ini sudah dipakai karyawan lain.',
            'machine_pin.regex' => 'PIN mesin hanya boleh berisi angka atau huruf.',
            'user_id.required' => 'Pilih akun login supaya karyawan bisa absen dari HP.',
            'user_id.unique' => 'Akun ini sudah terhubung ke karyawan lain.',
        ]);

        $data['is_active'] = $request->boolean('is_active');

        // Atasan tidak boleh melingkar (A atasan B, B atasan A).
        if ($employee && ! empty($data['supervisor_id'])) {
            $seen = [$employee->id];
            $cursor = (int) $data['supervisor_id'];
            while ($cursor && count($seen) < 50) {
                if (in_array($cursor, $seen, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['supervisor_id' => 'Pilihan atasan ini membuat rantai atasan melingkar.']);
                }
                $seen[] = $cursor;
                $cursor = (int) Employee::query()->whereKey($cursor)->value('supervisor_id');
            }
        }

        return $data;
    }

    /**
     * Role akun login mengikuti role bawaan jabatan, kalau admin mencentang
     * "Samakan role akun". Akun super admin dan role super admin (bagi yang
     * bukan super admin) tidak diubah.
     */
    protected function syncAccountRole(Request $request, Employee $employee): string
    {
        if (! $request->boolean('sync_role') || ! $employee->user_id || ! $employee->job_position_id) {
            return '';
        }

        $employee->load(['user.role', 'jobPosition.role']);
        $user = $employee->user;
        $role = $employee->jobPosition->role;

        if (! $user || ! $role || $user->role_id === $role->id) {
            return '';
        }

        if ($user->isSuperAdmin() || ($role->is_super_admin && ! $request->user()->isSuperAdmin())
            || ! $request->user()->can('users.update')) {
            return ' Role akun tidak diubah otomatis.';
        }

        $user->update(['role_id' => $role->id]);

        return " Role akun {$user->name} sekarang {$role->name}.";
    }

    /**
     * @return array<string, mixed>
     */
    protected function formData(?Employee $employee): array
    {
        $users = User::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $employee?->user_id))
            ->whereDoesntHave('employee', fn ($query) => $query->when($employee, fn ($q) => $q->whereKeyNot($employee->id)))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role_id']);

        return [
            'employee' => $employee,
            'positions' => JobPosition::query()->with('role:id,name')
                ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $employee?->job_position_id))
                ->orderBy('name')->get(['id', 'name', 'role_id']),
            'code' => $employee?->code ?? Employee::nextCode(),
            'users' => $users,
            'shifts' => WorkShift::query()->where('is_active', true)->orWhere('id', $employee?->work_shift_id)->orderBy('start_time')->get(),
            'supervisors' => Employee::query()->where('is_active', true)->when($employee, fn ($q) => $q->whereKeyNot($employee->id))
                ->orderBy('name')->get(['id', 'code', 'name', 'position']),
            'patterns' => \App\Models\ShiftPattern::query()->where('is_active', true)->orWhere('id', $employee?->shift_pattern_id)->orderBy('name')->get(['id', 'name', 'cycle']),
            'employmentStatuses' => Employee::EMPLOYMENT_STATUSES,
            'defaultMethod' => AppSetting::get(AppSetting::ATTENDANCE_DEFAULT_METHOD) ?? Employee::METHOD_BOTH,
        ];
    }
}
