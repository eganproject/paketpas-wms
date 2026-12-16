<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShiftPattern;
use App\Models\WorkShift;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/** Pola shift berulang (rotasi). */
class ShiftPatternController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:schedules.view', only: ['index']),
            new Middleware('can:schedules.update', except: ['index']),
        ];
    }

    public function index(Request $request): View
    {
        return view('admin.shift-patterns.index', [
            'patterns' => ShiftPattern::query()
                ->withCount(['employees' => fn ($q) => $q->where('is_active', true)])
                ->when($request->filled('search'), fn ($q) => $q->whereLike('name', '%'.$request->string('search')->trim().'%'))
                ->orderByDesc('is_active')->orderBy('name')
                ->get(),
            'shifts' => WorkShift::query()->orderByDesc('is_active')->orderBy('start_time')->get(['id', 'name', 'start_time', 'end_time', 'is_active']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $pattern = ShiftPattern::create($this->validated($request));

        return back()->with('success', "Pola {$pattern->name} ditambahkan.");
    }

    public function update(Request $request, ShiftPattern $shiftPattern): RedirectResponse
    {
        $shiftPattern->update($this->validated($request));

        return back()->with('success', "Pola {$shiftPattern->name} diperbarui.");
    }

    public function destroy(ShiftPattern $shiftPattern): RedirectResponse
    {
        if ($shiftPattern->employees()->exists()) {
            return back()->with('error', 'Pola ini masih dipakai karyawan. Lepas dulu di Jadwal Shift, atau nonaktifkan.');
        }

        $shiftPattern->delete();

        return back()->with('success', 'Pola shift dihapus.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'cycle' => ['required', 'array', 'min:1', 'max:'.ShiftPattern::MAX_CYCLE_DAYS],
            'cycle.*' => ['nullable', 'integer', TenantRule::exists('work_shifts', 'id')],
            'is_active' => ['boolean'],
        ], [
            'cycle.required' => 'Isi minimal satu hari dalam putaran.',
            'cycle.max' => 'Putaran paling panjang '.ShiftPattern::MAX_CYCLE_DAYS.' hari.',
        ]);

        $data['cycle'] = array_map(fn ($id) => $id ? (int) $id : null, array_values($data['cycle']));
        $data['is_active'] = $request->boolean('is_active', true);

        if (array_filter($data['cycle']) === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['cycle' => 'Pola harus punya minimal satu hari kerja.']);
        }

        return $data;
    }
}
