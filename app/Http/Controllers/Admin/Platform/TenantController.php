<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantProvisioner;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Halaman admin platform: daftar klien (tenant), membuat klien baru beserta
 * admin pertamanya, menonaktifkan klien, dan membuat token API stok.
 * Tidak pernah membuka data operasional klien.
 */
class TenantController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:platform.tenants')];
    }

    public function index(): View
    {
        $tenants = Tenant::query()
            ->withCount(['users' => fn ($query) => $query->withoutGlobalScope(TenantScope::class)])
            ->orderBy('id')
            ->get();

        $modules = app(ModuleAccess::class);
        // Status modul tiap klien: setelan manual dan hasil akhirnya.
        $moduleState = $tenants->mapWithKeys(fn (Tenant $tenant) => [$tenant->id => collect(ModuleAccess::codes())
            ->mapWithKeys(fn (string $code) => [$code => [
                'source' => $modules->source($tenant->id, $code),
                'enabled' => $modules->enabled($tenant->id, $code),
            ]])->all()]);

        return view('admin.platform.tenants.index', compact('tenants', 'moduleState'));
    }

    public function store(Request $request, TenantProvisioner $provisioner): RedirectResponse
    {
        $request->merge([
            'slug' => Str::slug((string) ($request->input('slug') ?: $request->input('name'))),
            'admin_email' => Str::lower((string) $request->input('admin_email')),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('tenants', 'slug')],
            'admin_name' => ['required', 'string', 'max:255'],
            // Email login unik di seluruh Paketpas (lihat catatan di PR #9).
            'admin_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'admin_password' => ['required', 'string', 'min:8'],
        ]);

        ['tenant' => $tenant] = $provisioner->create(
            $data['name'], $data['slug'], $data['admin_name'], $data['admin_email'], $data['admin_password'],
        );

        return back()->with('success', "Klien {$tenant->name} dibuat. Admin pertamanya bisa login dengan {$data['admin_email']}.");
    }

    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
            // Setelan manual modul berbayar: ikut paket / selalu aktif / selalu mati.
            'modules' => ['sometimes', 'array'],
            'modules.*' => ['string', Rule::in(array_keys(ModuleAccess::OVERRIDE_LABELS))],
        ]);
        $data['is_active'] = $request->boolean('is_active');

        foreach (array_intersect_key($data['modules'] ?? [], ModuleAccess::MODULES) as $module => $mode) {
            $tenant->setModuleOverride($module, $mode);
        }
        unset($data['modules']);

        if (! $data['is_active'] && $tenant->id === $request->user()->tenant_id) {
            throw ValidationException::withMessages([
                'is_active' => 'Tenant Anda sendiri tidak bisa dinonaktifkan dari sini.',
            ]);
        }

        $tenant->update($data);

        return back()->with('success', $tenant->is_active
            ? "Klien {$tenant->name} aktif."
            : "Klien {$tenant->name} dinonaktifkan. Penggunanya tidak bisa login dan token API-nya ditolak.");
    }

    public function rotateStockApiToken(Request $request, Tenant $tenant, TenantProvisioner $provisioner): RedirectResponse|JsonResponse
    {
        $token = $provisioner->rotateStockApiToken($tenant);

        if (NextFrontendResponses::wantsNext($request)) {
            // Flash berisi token disaring dari JSON (nama kuncinya rahasia), jadi
            // tampilan Next.js menerima token sekali di jawaban ini saja, sama
            // seperti Blade yang menampilkannya sekali setelah redirect.
            return response()->json([
                'redirect' => '/admin/platform/tenants',
                'flash' => ['success' => "Token API stok baru untuk {$tenant->name} dibuat. Token lama tidak berlaku lagi."],
                'new_stock_api_key' => ['tenant' => $tenant->name, 'value' => $token],
            ])->header('Cache-Control', 'no-store, private');
        }

        return back()
            ->with('success', "Token API stok baru untuk {$tenant->name} dibuat. Token lama tidak berlaku lagi.")
            ->with('stock_api_token', ['tenant' => $tenant->name, 'token' => $token]);
    }
}
