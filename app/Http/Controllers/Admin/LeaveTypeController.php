<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceLeave;
use App\Models\LeaveType;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Jenis cuti & izin milik klien. */
class LeaveTypeController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:leaves.view', only: ['index']),
            new Middleware('can:leaves.types', except: ['index']),
        ];
    }

    public function index(): View
    {
        LeaveType::ensureDefaults();

        return view('admin.leave-types.index', [
            'types' => LeaveType::query()->withCount('leaves')->orderBy('sort')->orderBy('name')->get(),
            'categories' => AttendanceLeave::TYPES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $type = LeaveType::create($this->validated($request, null) + ['sort' => (int) LeaveType::query()->max('sort') + 1]);

        return back()->with('success', "Jenis {$type->name} ditambahkan.");
    }

    public function update(Request $request, LeaveType $leaveType): RedirectResponse
    {
        $data = $this->validated($request, $leaveType);

        // Jenis sistem: kategori & saldo tidak boleh diubah supaya hitungan tetap benar.
        if ($leaveType->system_key) {
            unset($data['category'], $data['uses_balance']);
        }

        $leaveType->update($data);

        return back()->with('success', "Jenis {$leaveType->name} diperbarui.");
    }

    public function destroy(LeaveType $leaveType): RedirectResponse
    {
        if ($leaveType->system_key) {
            return back()->with('error', 'Jenis bawaan sistem tidak bisa dihapus. Nonaktifkan bila tidak dipakai.');
        }

        if ($leaveType->leaves()->exists()) {
            return back()->with('error', 'Jenis ini sudah dipakai. Nonaktifkan saja supaya riwayatnya tetap utuh.');
        }

        $leaveType->delete();

        return back()->with('success', 'Jenis cuti dihapus.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?LeaveType $type): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'alpha_dash', TenantRule::unique('leave_types', 'code')->ignore($type?->id)],
            'name' => ['required', 'string', 'max:80'],
            'category' => ['required', Rule::in(array_keys(AttendanceLeave::TYPES))],
            'uses_balance' => ['boolean'],
            'annual_quota' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'requires_attachment' => ['boolean'],
            'allow_half_day' => ['boolean'],
            'max_days_per_request' => ['nullable', 'integer', 'min:1', 'max:365'],
            'min_notice_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'is_active' => ['boolean'],
        ], [
            'code.unique' => 'Kode ini sudah dipakai jenis lain.',
        ]);

        foreach (['uses_balance', 'requires_attachment', 'allow_half_day', 'is_active'] as $flag) {
            $data[$flag] = $request->boolean($flag, $flag === 'is_active' || $flag === 'allow_half_day');
        }
        $data['annual_quota'] = (float) ($data['annual_quota'] ?? 0);
        $data['min_notice_days'] = (int) ($data['min_notice_days'] ?? 0);
        $data['code'] = strtoupper($data['code']);

        return $data;
    }
}
