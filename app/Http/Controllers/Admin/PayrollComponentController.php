<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PayrollComponent;
use App\Payroll\PayrollConfig;
use App\Payroll\TaxDefaults;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Komponen Gaji: tunjangan dan potongan berulang yang bisa dipasang ke
 * karyawan (atau ke semua karyawan sekaligus).
 */
class PayrollComponentController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:payroll.view', only: ['index']),
            new Middleware('can:payroll.settings', except: ['index']),
        ];
    }

    public function index(): View
    {
        $config = PayrollConfig::make();

        return view('admin.payroll-components.index', [
            'components' => PayrollComponent::query()->withCount('assignments')->orderBy('kind')->orderBy('sort')->orderBy('name')->get(),
            'kinds' => collect(PayrollComponent::KINDS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'calculations' => collect(PayrollComponent::CALCULATIONS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'settings' => $config->summary(),
            'labels' => [
                'tax_methods' => PayrollConfig::TAX_METHODS,
                'absence' => PayrollConfig::ABSENCE_MODES,
                'late' => PayrollConfig::LATE_MODES,
                'bpjs_bases' => PayrollConfig::BPJS_BASES,
                'ptkp' => TaxDefaults::PTKP_STATUSES,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $component = PayrollComponent::create($this->validated($request, null));

        return back()->with('success', "Komponen {$component->name} ditambahkan.");
    }

    public function update(Request $request, PayrollComponent $payrollComponent): RedirectResponse
    {
        $payrollComponent->update($this->validated($request, $payrollComponent));

        return back()->with('success', "Komponen {$payrollComponent->name} diperbarui. Proses gaji draft perlu dihitung ulang supaya ikut berubah.");
    }

    public function destroy(PayrollComponent $payrollComponent): RedirectResponse
    {
        $name = $payrollComponent->name;
        $payrollComponent->delete();

        return back()->with('success', "Komponen {$name} dihapus. Slip gaji yang sudah disetujui tidak berubah.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?PayrollComponent $component): array
    {
        $request->merge(['code' => Str::slug((string) ($request->input('code') ?: $request->input('name')), '_')]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['required', 'string', 'max:30', TenantRule::unique('payroll_components', 'code')->ignore($component)],
            'kind' => ['required', Rule::in(array_keys(PayrollComponent::KINDS))],
            'calculation' => ['required', Rule::in(array_keys(PayrollComponent::CALCULATIONS))],
            'default_amount' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'is_fixed' => ['boolean'],
            'is_taxable' => ['boolean'],
            'applies_to_all' => ['boolean'],
            'is_active' => ['boolean'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:999'],
        ], [
            'code.unique' => 'Kode komponen ini sudah dipakai.',
        ]);

        if ($data['calculation'] === 'percent_of_base' && $data['default_amount'] > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['default_amount' => 'Persen tidak boleh lebih dari 100.']);
        }

        $earning = $data['kind'] === PayrollComponent::EARNING;

        return [
            ...$data,
            'is_fixed' => $earning && $request->boolean('is_fixed') && $data['calculation'] !== 'per_present_day',
            'is_taxable' => $earning ? $request->boolean('is_taxable', true) : false,
            'applies_to_all' => $request->boolean('applies_to_all'),
            'is_active' => $request->boolean('is_active', true),
            'sort' => $data['sort'] ?? 0,
        ];
    }
}
