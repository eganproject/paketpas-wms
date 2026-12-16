<?php

namespace App\Http\Controllers\Admin;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

class UserController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:users.view', only: ['index', 'show']),
            new Middleware('can:users.create', only: ['create', 'store']),
            new Middleware('can:users.update', only: ['edit', 'update', 'updatePermissions']),
            new Middleware('can:permissions.update', only: ['updatePermissions']),
            new Middleware('can:users.delete', only: ['destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $users = User::query()
            ->with('role')
            ->when($request->string('search')->trim()->value(), function ($query, string $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereLike('name', "%{$search}%")
                        ->orWhereLike('email', "%{$search}%")
                        ->orWhereLike('phone', "%{$search}%");
                });
            })
            ->when($request->filled('role'), fn ($query) => $query->where('role_id', $request->integer('role')))
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->input('status') === 'active'))
            ->latest()
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'name' => 'name',
                'role' => fn ($query, $dir) => $query->orderBy(
                    Role::select('name')->whereColumn('roles.id', 'users.role_id'), $dir
                ),
                'phone' => 'phone',
                'status' => 'is_active',
                'last_login' => 'last_login_at',
            ]))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $roles = Role::orderBy('name')->get();

        return view('admin.users.index', compact('users', 'roles'));
    }

    public function create(): View
    {
        return view('admin.users.create', [
            // Izinnya ikut dimuat supaya kartu role bisa menjelaskan
            // kemampuan tiap role dengan bahasa manusia.
            'roles' => $this->assignableRoles(),
            'employees' => $this->linkableEmployees(null),
            'linkEmployees' => $this->employeesEnabled(),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $employeeId = $data['employee_id'] ?? null;
        unset($data['employee_id']);

        $user = User::create($data);

        if ($this->employeesEnabled()) {
            $this->linkEmployee($user, $employeeId);
        }

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Pengguna berhasil ditambahkan.');
    }

    public function show(User $user): View
    {
        $user->load('role.permissions', 'permissionOverrides');

        return view('admin.users.show', compact('user'));
    }

    public function edit(User $user): View
    {
        abort_unless(\App\Support\AccessGuard::mayManage(auth()->user(), $user), 403);

        return view('admin.users.edit', [
            'user' => $user,
            // Izinnya ikut dimuat supaya kartu role bisa menjelaskan
            // kemampuan tiap role dengan bahasa manusia.
            'roles' => $this->assignableRoles(),
            'employees' => $this->linkableEmployees($user),
            'linkEmployees' => $this->employeesEnabled(),
            ...$this->permissionOverrideData($user),
        ]);
    }

    /**
     * Izin per pengguna: tambahan atau pencabutan di atas izin perannya,
     * mis. satu staf boleh mengatur harga walau perannya tidak.
     */
    public function updatePermissions(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless(\App\Support\AccessGuard::mayManage($actor, $user), 403);

        $back = redirect()->route('admin.users.edit', $user);

        if ($user->isSuperAdmin()) {
            return $back->with('error', 'Super admin selalu memiliki semua hak akses; pengecualian tidak berlaku.');
        }

        $validated = $request->validate([
            'overrides' => ['present', 'array'],
            'overrides.*.permission_id' => ['required', 'integer', 'distinct', 'exists:permissions,id'],
            'overrides.*.allowed' => ['required', 'boolean'],
        ]);

        $new = collect($validated['overrides'])
            ->mapWithKeys(fn (array $row) => [(int) $row['permission_id'] => (bool) $row['allowed']]);
        $old = $user->permissionOverrides()->get()
            ->mapWithKeys(fn ($permission) => [(int) $permission->id => (bool) $permission->pivot->allowed]);

        $touched = $new->keys()->merge($old->keys())->unique()
            ->filter(fn (int $id) => $new->get($id) !== $old->get($id))
            ->values()->all();

        if (\App\Support\AccessGuard::unheldOverrides($actor, $touched)) {
            return $back->with('error', 'Anda hanya bisa memberi atau mencabut hak akses yang Anda miliki sendiri.');
        }

        $user->permissionOverrides()->sync(
            $new->map(fn (bool $allowed) => ['allowed' => $allowed])->all(),
        );

        return $back->with('success', "Hak akses khusus {$user->name} disimpan.");
    }

    /** @return array<string, mixed> */
    protected function permissionOverrideData(User $user): array
    {
        $actor = request()->user();
        $user->loadMissing('role.permissions', 'permissionOverrides');

        return [
            'permissionGroups' => \App\Models\Permission::orderBy('id')->get()->groupBy('group'),
            'rolePermissionIds' => $user->role?->is_super_admin
                ? \App\Models\Permission::pluck('id')->all()
                : ($user->role?->permissions->pluck('id')->all() ?? []),
            'overrides' => $user->permissionOverrides
                ->map(fn ($permission) => ['permission_id' => $permission->id, 'allowed' => (bool) $permission->pivot->allowed])
                ->values(),
            'canManagePermissions' => $actor->can('permissions.update') && ! $user->isSuperAdmin(),
            'grantablePermissionIds' => $actor->isSuperAdmin() ? null : \App\Support\AccessGuard::heldPermissionIds($actor),
        ];
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $data = $request->validated();
        $employeeId = $data['employee_id'] ?? null;
        unset($data['employee_id']);

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        $user->update($data);

        // Modul Absensi & Karyawan tertutup: tautan karyawan tidak diubah.
        if ($request->has('employee_id') && $this->employeesEnabled()) {
            $this->linkEmployee($user, $employeeId);
        }

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Data pengguna berhasil diperbarui.');
    }

    public function destroy(User $user): RedirectResponse
    {
        if ($user->is(auth()->user())) {
            return back()->with('error', 'Anda tidak dapat menghapus akun Anda sendiri.');
        }

        if (! \App\Support\AccessGuard::mayManage(auth()->user(), $user)) {
            return back()->with('error', 'Hanya super admin yang bisa menghapus akun super admin.');
        }

        if (\App\Support\AccessGuard::isLastActiveSuperAdmin($user)) {
            return back()->with('error', 'Ini satu-satunya super admin yang aktif dan tidak dapat dihapus.');
        }

        $user->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Pengguna berhasil dihapus.');
    }

    /**
     * Karyawan yang bisa dihubungkan ke akun ini, dengan role bawaan jabatannya
     * supaya form bisa langsung mengisi role.
     */
    protected function linkableEmployees(?User $user)
    {
        if (! $this->employeesEnabled()) {
            return collect();
        }

        return Employee::query()
            ->with('jobPosition:id,name,role_id')
            ->where(fn ($query) => $query->whereNull('user_id')->when($user, fn ($q) => $q->orWhere('user_id', $user->id)))
            ->where(fn ($query) => $query->where('is_active', true)->when($user, fn ($q) => $q->orWhere('user_id', $user->id)))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'phone', 'position', 'job_position_id', 'user_id']);
    }

    /**
     * Data karyawan termasuk modul berbayar Absensi & Karyawan.
     */
    protected function employeesEnabled(): bool
    {
        return app(ModuleAccess::class)->enabled(auth()->user()?->tenant_id, ModuleAccess::ATTENDANCE);
    }

    /**
     * Hubungkan akun ke karyawan (atau lepaskan kalau dikosongkan).
     */
    protected function linkEmployee(User $user, ?int $employeeId): void
    {
        Employee::query()
            ->where('user_id', $user->id)
            ->when($employeeId, fn ($query) => $query->whereKeyNot($employeeId))
            ->update(['user_id' => null]);

        if ($employeeId) {
            Employee::whereKey($employeeId)->update(['user_id' => $user->id]);
        }
    }

    /**
     * Role yang boleh dipilih: super admin hanya ditawarkan kepada super admin.
     */
    protected function assignableRoles()
    {
        return Role::with('permissions')
            ->when(! auth()->user()->isSuperAdmin(), fn ($query) => $query->where('is_super_admin', false))
            ->orderBy('name')
            ->get();
    }
}
