<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

class RoleController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:roles.view', only: ['index']),
            new Middleware('can:roles.create', only: ['create', 'store']),
            new Middleware('can:roles.update', only: ['edit', 'update']),
            new Middleware('can:roles.delete', only: ['destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $roles = Role::query()
            ->withCount(['users', 'permissions'])
            ->when($request->string('search')->trim()->value(), function ($query, string $search) {
                $query->whereLike('name', "%{$search}%")
                    ->orWhereLike('slug', "%{$search}%");
            })
            ->orderBy('name')
            ->paginate(Listing::perPage($request, 12, options: [12, 24, 48, 96]))
            ->withQueryString();

        return view('admin.roles.index', compact('roles'));
    }

    public function create(): View
    {
        return view('admin.roles.create', [
            'permissionGroups' => $this->permissionGroups(),
            'assigned' => [],
            'grantable' => $this->grantable(null),
        ]);
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $role = Role::create($data);
        $role->permissions()->sync($data['permissions'] ?? []);

        return redirect()
            ->route('admin.roles.index')
            ->with('success', 'Peran berhasil ditambahkan.');
    }

    public function edit(Request $request, Role $role): View
    {
        return view('admin.roles.edit', [
            'role' => $role,
            'permissionGroups' => $this->permissionGroups(),
            'assigned' => $role->permissions->pluck('id')->all(),
            'grantable' => $this->grantable($role),
        ] + (NextFrontendResponses::wantsNext($request)
            // Blade menghitung ini langsung di view; tampilan Next.js butuh angkanya.
            ? ['usersCount' => $role->users()->count()]
            : []));
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        $data = $request->validated();

        $role->update($data);
        $role->permissions()->sync($data['permissions'] ?? []);

        return redirect()
            ->route('admin.roles.index')
            ->with('success', 'Peran berhasil diperbarui.');
    }

    public function destroy(Role $role): RedirectResponse
    {
        if ($role->is_super_admin) {
            return back()->with('error', 'Peran super admin tidak dapat dihapus.');
        }

        if ($role->users()->exists()) {
            return back()->with('error', 'Peran masih digunakan oleh pengguna lain.');
        }

        $role->delete();

        return redirect()
            ->route('admin.roles.index')
            ->with('success', 'Peran berhasil dihapus.');
    }

    /**
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, Permission>>
     */
    protected function permissionGroups()
    {
        return Permission::orderBy('id')->get()->groupBy('group');
    }

    /**
     * Akses yang boleh dicentang pengguna ini: null bagi super admin, selain
     * itu akses miliknya sendiri ditambah yang sudah dimiliki peran ini.
     * Penjaga sebenarnya tetap di validasi (AccessGuard); ini hanya supaya
     * kotak yang pasti ditolak tampil abu-abu.
     *
     * @return array<int, int>|null
     */
    protected function grantable(?Role $role): ?array
    {
        $actor = request()->user()->loadMissing('role.permissions');

        if ($actor->isSuperAdmin()) {
            return null;
        }

        return array_values(array_unique(array_merge(
            $actor->role?->permissions->pluck('id')->all() ?? [],
            $role?->permissions->pluck('id')->all() ?? [],
        )));
    }
}
