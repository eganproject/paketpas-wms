<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\ShiftPattern;
use App\Models\WorkSchedule;
use App\Models\WorkShift;
use App\Services\Attendance\ScheduleResolver;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Jadwal shift (roster): siapa kerja shift apa di tanggal berapa.
 * Satu layar per minggu/dua minggu; ubah satu sel atau banyak sekaligus.
 */
class ScheduleController extends Controller implements HasMiddleware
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
        $days = in_array((int) $request->input('days'), [7, 14], true) ? (int) $request->input('days') : 7;
        $start = $this->date($request->input('start')) ?? CarbonImmutable::today()->startOfWeek();
        $end = $start->addDays($days - 1);
        $search = $request->string('search')->trim()->value();

        $employees = Employee::query()
            ->with(['workShift', 'shiftPattern:id,name'])
            ->where('is_active', true)
            ->search($search)
            ->when($request->filled('position'), fn ($q) => $q->where('job_position_id', $request->integer('position')))
            ->when($request->filled('pattern'), fn ($q) => $request->input('pattern') === 'none'
                ? $q->whereNull('shift_pattern_id')
                : $q->where('shift_pattern_id', $request->integer('pattern')))
            ->when($request->filled('shift'), fn ($q) => $q->where('work_shift_id', $request->integer('shift')))
            ->orderBy('name')
            ->paginate(Listing::perPage($request, default: 25))
            ->withQueryString();

        $resolver = new ScheduleResolver(collect($employees->items()), $start, $end);
        $holidays = Holiday::query()
            ->whereDate('date', '>=', $start->format('Y-m-d'))
            ->whereDate('date', '<=', $end->format('Y-m-d'))
            ->get()
            ->keyBy(fn (Holiday $h) => $h->date->format('Y-m-d'));
        $dates = collect(CarbonPeriod::create($start, $end))->map(fn ($d) => CarbonImmutable::parse($d));

        $rows = collect($employees->items())->map(fn (Employee $employee) => [
            'employee' => [
                'id' => $employee->id,
                'code' => $employee->code,
                'name' => $employee->name,
                'position' => $employee->position,
                'pattern' => $employee->shiftPattern?->name,
                'shift' => $employee->workShift?->name,
            ],
            'days' => $dates->mapWithKeys(function (CarbonImmutable $date) use ($resolver, $employee) {
                $resolved = $resolver->resolve($employee, $date);

                return [$date->format('Y-m-d') => [
                    'shift_id' => $resolved['shift']?->id,
                    'label' => $resolved['shift']?->name,
                    'time' => $resolved['shift']?->timeRange(),
                    'source' => $resolved['source'],
                    'scheduled' => $resolved['scheduled'],
                    'note' => $resolved['note'],
                ]];
            }),
        ]);

        return view('admin.schedules.index', [
            'rows' => $rows,
            'meta' => [
                'current_page' => $employees->currentPage(), 'last_page' => $employees->lastPage(), 'per_page' => $employees->perPage(),
                'total' => $employees->total(), 'from' => $employees->firstItem(), 'to' => $employees->lastItem(),
            ],
            'dates' => $dates->map(fn (CarbonImmutable $date) => [
                'date' => $date->format('Y-m-d'),
                'label' => $date->translatedFormat('D j/n'),
                'weekday' => $date->isoWeekday(),
                'holiday' => $holidays->get($date->format('Y-m-d'))?->name,
                'working' => $rows->filter(fn (array $row) => $row['days'][$date->format('Y-m-d')]['shift_id'] !== null)->count(),
            ])->values(),
            'start' => $start->format('Y-m-d'),
            'days' => $days,
            'shifts' => WorkShift::query()->where('is_active', true)->orderBy('start_time')->get(['id', 'name', 'start_time', 'end_time', 'work_days']),
            'patterns' => ShiftPattern::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'cycle']),
            'positions' => \App\Models\JobPosition::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Isi jadwal banyak karyawan × banyak tanggal sekaligus. */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:500'],
            'employee_ids.*' => ['integer', TenantRule::exists('employees', 'id')],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'mode' => ['required', Rule::in(['shift', 'off', 'reset'])],
            'work_shift_id' => ['nullable', 'required_if:mode,shift', 'integer', TenantRule::exists('work_shifts', 'id')],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'note' => ['nullable', 'string', 'max:160'],
        ], [
            'employee_ids.required' => 'Pilih karyawan dulu.',
            'work_shift_id.required_if' => 'Pilih shift.',
            'to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal.',
        ]);

        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);

        if ($from->diffInDays($to) > 92) {
            throw ValidationException::withMessages(['to' => 'Paling banyak 3 bulan sekali ubah.']);
        }

        $weekdays = array_map('intval', $data['weekdays'] ?? []);
        $dates = collect(CarbonPeriod::create($from, $to))
            ->map(fn ($d) => CarbonImmutable::parse($d))
            ->filter(fn (CarbonImmutable $d) => $weekdays === [] || in_array($d->isoWeekday(), $weekdays, true))
            ->map(fn (CarbonImmutable $d) => $d->format('Y-m-d'))
            ->values();

        if ($dates->isEmpty()) {
            throw ValidationException::withMessages(['weekdays' => 'Tidak ada tanggal yang cocok dengan hari yang dipilih.']);
        }

        DB::transaction(function () use ($data, $dates, $request) {
            foreach ($data['employee_ids'] as $employeeId) {
                if ($data['mode'] === 'reset') {
                    $ids = WorkSchedule::query()->where('employee_id', $employeeId)
                        ->whereDate('date', '>=', $dates->first())->whereDate('date', '<=', $dates->last())
                        ->get(['id', 'date'])
                        ->filter(fn (WorkSchedule $row) => $dates->contains($row->date->format('Y-m-d')))
                        ->pluck('id');
                    WorkSchedule::query()->whereIn('id', $ids)->delete();

                    continue;
                }

                foreach ($dates as $date) {
                    WorkSchedule::put((int) $employeeId, $date, $data['mode'] === 'off' ? null : (int) $data['work_shift_id'], $data['note'] ?? null, $request->user()->id);
                }
            }
        });

        $count = count($data['employee_ids']) * $dates->count();

        return back()->with('success', match ($data['mode']) {
            'reset' => 'Jadwal dikembalikan ke pola/jam kerja masing-masing karyawan.',
            'off' => "{$count} hari jadwal diubah jadi libur.",
            default => "{$count} hari jadwal diisi.",
        });
    }

    /** Pasang (atau lepas) pola shift ke karyawan. */
    public function applyPattern(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:500'],
            'employee_ids.*' => ['integer', TenantRule::exists('employees', 'id')],
            'shift_pattern_id' => ['nullable', 'integer', TenantRule::exists('shift_patterns', 'id')],
            'pattern_start_date' => ['nullable', 'required_with:shift_pattern_id', 'date'],
        ], [
            'employee_ids.required' => 'Pilih karyawan dulu.',
            'pattern_start_date.required_with' => 'Isi tanggal hari pertama pola.',
        ]);

        Employee::query()->whereIn('id', $data['employee_ids'])->update([
            'shift_pattern_id' => $data['shift_pattern_id'] ?? null,
            'pattern_start_date' => isset($data['shift_pattern_id']) ? $data['pattern_start_date'] : null,
        ]);

        return back()->with('success', isset($data['shift_pattern_id'])
            ? 'Pola shift dipasang ke '.count($data['employee_ids']).' karyawan.'
            : 'Pola shift dilepas; jadwal kembali mengikuti jam kerja karyawan.');
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::parse($value) : null;
    }
}
