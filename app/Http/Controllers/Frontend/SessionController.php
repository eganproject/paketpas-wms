<?php

namespace App\Http\Controllers\Frontend;

use App\Billing\BillingState;
use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Subscription;
use App\Support\Navigation;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Data awal tampilan Next.js: siapa yang masuk, tenantnya, izin, status
 * langganan, dan menu yang boleh dibuka. Menu memakai sumber yang sama
 * dengan App\Support\Navigation.
 */
class SessionController extends Controller
{
    public function __invoke(Request $request, BillingState $billing, ModuleAccess $modules): JsonResponse
    {
        $user = $request->user();
        $tenant = $user->tenant_id ? Tenant::query()->find($user->tenant_id) : null;
        $subscription = $billing->subscription($user->tenant_id);

        $permissions = Permission::query()->orderBy('slug')->pluck('slug')
            ->filter(fn (string $slug) => $user->can($slug))
            ->values();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'initials' => $user->initials(),
                'role' => $user->role?->name,
                'is_super_admin' => $user->isSuperAdmin(),
                'is_platform_admin' => $user->isPlatformAdmin(),
            ],
            'tenant' => $tenant ? ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug] : null,
            'permissions' => $permissions,
            'billing' => $subscription ? [
                'status' => $subscription->status,
                'status_label' => $subscription->statusLabel(),
                'read_only' => $subscription->isReadOnly(),
                'past_due' => $subscription->status === Subscription::PAST_DUE,
                'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            ] : null,
            // Modul per paket: daftar dan status untuk klien yang sedang masuk.
            'modules' => collect(ModuleAccess::catalog())->map(fn (array $module) => $module + [
                'enabled' => $modules->enabled($user->tenant_id, $module['code']),
            ])->values(),
            'module_override_labels' => ModuleAccess::OVERRIDE_LABELS,
            // Nilai Pengaturan Modul yang berlaku (hanya modul yang terbuka),
            // supaya form bisa menandai kolom wajib, menyembunyikan tombol, dsb.
            // Penjaga sebenarnya tetap di Laravel.
            'settings' => $this->settings($user->tenant_id),
            'navigation' => collect(Navigation::sections())->map(fn (array $section) => [
                'key' => $section['key'],
                'label' => $section['label'],
                'icon' => $section['icon'],
                'items' => collect($section['items'])->map(fn (array $item) => [
                    'label' => $item['label'],
                    'icon' => $item['icon'],
                    'href' => $this->path($item['href']),
                    'badge' => $item['badge'],
                    'keywords' => $item['keywords'],
                    'create' => $item['create'] ? $this->path($item['create']) : null,
                    'tabs' => collect($item['tabs'])->map(fn (array $tab) => [
                        'label' => $tab['label'],
                        'icon' => $tab['icon'],
                        'href' => $this->path($tab['href']),
                        'badge' => $tab['badge'],
                        'keywords' => $tab['keywords'],
                        'create' => $tab['create'] ? $this->path($tab['create']) : null,
                    ])->values(),
                ])->values(),
            ])->values(),
            'csrf_token' => csrf_token(),
        ]);
    }

    /** @return array<string, mixed>|object */
    protected function settings(?int $tenantId): array
    {
        $settings = app(\App\Modules\ModuleSettings::class);
        $values = [];

        foreach (app(\App\Modules\ModuleRegistry::class)->all() as $definition) {
            if (! $settings->available($definition, $tenantId)) {
                continue;
            }
            foreach ($definition->settings() as $setting) {
                $values[$setting->key] = $settings->get($setting->key);
            }
        }

        // Objek JSON, juga bila kosong.
        return $values === [] ? (object) [] : $values;
    }

    protected function path(string $url): string
    {
        return parse_url($url, PHP_URL_PATH) ?: '/';
    }
}
