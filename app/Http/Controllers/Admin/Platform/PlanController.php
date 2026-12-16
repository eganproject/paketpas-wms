<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Platform\PlatformAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Paket langganan. Hanya admin platform. Paket tidak dihapus (masih
 * dipakai invoice lama); cukup dinonaktifkan supaya tidak bisa dipilih.
 */
class PlanController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:platform.billing')];
    }

    public function index(): View
    {
        $plans = Plan::query()->withCount('subscriptions')->orderBy('sort_order')->orderBy('id')->get();

        return view('admin.platform.plans.index', compact('plans'));
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['code' => Str::slug((string) ($request->input('code') ?: $request->input('name')))]);
        $plan = Plan::query()->create($this->validated($request));
        PlatformAudit::record(null, 'plan.created', "Paket {$plan->name} dibuat (Rp ".number_format((int) $plan->price_monthly, 0, ',', '.').'/bln)');

        return back()->with('success', "Paket {$plan->name} dibuat.");
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $before = $plan->only(['name', 'price_monthly', 'price_yearly', 'trial_days', 'max_stores', 'max_users', 'max_orders_per_month', 'max_skus', 'modules', 'is_active']);
        $plan->update($this->validated($request, $plan));
        $changes = PlatformAudit::diff($before, $plan->only(array_keys($before)));

        if ($changes !== []) {
            PlatformAudit::record(null, 'plan.updated', "Paket {$plan->name} diubah: ".implode(', ', array_keys($changes)), $changes);
        }

        return back()->with('success', "Paket {$plan->name} disimpan. Harga baru dipakai mulai invoice berikutnya.");
    }

    private function validated(Request $request, ?Plan $plan = null): array
    {
        $limit = ['nullable', 'integer', 'min:0', 'max:10000000'];

        $data = $request->validate([
            'code' => [$plan ? 'sometimes' : 'required', 'string', 'max:40', Rule::unique('plans', 'code')->ignore($plan?->id)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price_monthly' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'price_yearly' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'max_stores' => $limit,
            'max_users' => $limit,
            'max_orders_per_month' => $limit,
            'max_skus' => $limit,
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'modules' => ['nullable', 'array'],
            'modules.*' => ['string', Rule::in(ModuleAccess::codes())],
        ]);

        // Modul yang dibuka paket ini. Tidak ada yang dicentang = tanpa modul.
        $data['modules'] = array_values(array_unique($data['modules'] ?? []));

        $data['is_active'] = $request->boolean('is_active');
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);

        if ($plan) {
            unset($data['code']);
        }

        return $data;
    }
}
