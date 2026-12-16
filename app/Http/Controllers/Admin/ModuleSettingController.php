<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ModuleSettingChange;
use App\Modules\ModuleDefinition;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Halaman Pengaturan Modul: klien mengatur sendiri perilaku setiap modul
 * yang terbuka untuknya (mis. batas kirim pesanan, wajib selfie, BPJS).
 *
 * Satu halaman generik untuk semua modul; setelannya didaftarkan di
 * app/Modules/Definitions/. Modul yang ditutup pemilik SaaS
 * (App\Billing\ModuleAccess) tidak tampil dan tidak bisa diubah.
 */
class ModuleSettingController extends Controller
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleSettings $settings,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $visible = $this->settings->visibleTo($user);

        abort_if($visible === [], 403);

        $modules = collect($visible)->map(function (ModuleDefinition $definition) use ($user) {
            $values = $this->settings->values($definition);

            return [
                'key' => $definition->key(),
                'label' => $definition->label(),
                'description' => $definition->description(),
                'can_update' => $user->can($definition->settingsAbility()),
                'settings' => collect($definition->settings())
                    ->map(fn ($setting) => $setting->toArray($values[$setting->key]))
                    ->values()
                    ->all(),
            ];
        })->values();

        $changes = ModuleSettingChange::query()
            ->with('user:id,name')
            ->whereIn('module', $modules->pluck('key'))
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (ModuleSettingChange $change) => [
                'id' => $change->id,
                'module' => $change->module,
                'key' => $change->key,
                'label' => $this->registry->setting($change->key)?->label ?? $change->key,
                'old_value' => $change->old_value,
                'new_value' => $change->new_value,
                'user' => $change->user?->name,
                'created_at' => $change->created_at,
            ]);

        return view('admin.settings.index', [
            'modules' => $modules,
            'changes' => $changes,
        ]);
    }

    public function update(Request $request, string $module): RedirectResponse
    {
        $definition = $this->registry->find($module);
        $user = $request->user();

        abort_if($definition === null || $definition->settings() === [], 404);
        abort_unless($this->settings->available($definition, $user->tenant_id), 403,
            'Modul '.$definition->label().' tidak aktif untuk paket Anda.');
        abort_unless($user->can($definition->viewAbility()) && $user->can($definition->settingsAbility()), 403);

        $request->validate(['settings' => ['required', 'array']]);

        $changed = $this->settings->put($definition, $request->input('settings'), $user);

        return redirect()->route('admin.settings.index')->with('success', $changed === []
            ? 'Tidak ada perubahan pada pengaturan '.$definition->label().'.'
            : 'Pengaturan '.$definition->label().' disimpan.');
    }
}
