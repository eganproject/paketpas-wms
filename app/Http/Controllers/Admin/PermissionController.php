<?php

namespace App\Http\Controllers\Admin;

use App\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

class PermissionController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:permissions.view', only: ['index']),
            new Middleware('can:permissions.update', only: ['update']),
        ];
    }

    /**
     * Halaman Hak Akses lama.
     *
     * Hak akses sekarang diatur di halaman Peran (satu tempat untuk nama
     * peran dan aksesnya), jadi alamat lama diarahkan ke sana.
     */
    public function index(Request $request): RedirectResponse
    {
        $role = $request->filled('role') ? Role::find($request->integer('role')) : null;

        if ($role && $request->user()->can('roles.update')) {
            return redirect()->route('admin.roles.edit', $role, 301);
        }

        abort_unless($request->user()->can('roles.view'), 403);

        return redirect()->route('admin.roles.index', status: 301);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'role_id' => ['required', 'integer', TenantRule::exists('roles')],
            'permissions' => ['array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ]);

        $role = Role::findOrFail($validated['role_id']);
        $back = redirect()->route('admin.roles.edit', $role);

        if ($role->is_super_admin) {
            return $back->with('error', 'Role super admin selalu memiliki semua hak akses dan tidak perlu diatur.');
        }

        $permissions = $validated['permissions'] ?? [];

        if (\App\Support\AccessGuard::unheldPermissions($request->user(), $permissions, $role)) {
            return $back->with('error', 'Anda hanya bisa memberikan hak akses yang Anda miliki sendiri.');
        }

        $role->permissions()->sync($permissions);

        return $back->with('success', "Hak akses {$role->name} berhasil disimpan.");
    }
}
