<?php

namespace App\Http\Controllers\Admin;

use App\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Hr\ApprovalFlow;
use App\Hr\RequestFactory;
use App\Models\AttendanceLeave;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Support\Listing;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Izin, sakit & cuti: daftar semua (termasuk yang menunggu persetujuan) dan
 * catatan admin atas nama karyawan (langsung disetujui). Pengajuan karyawan
 * sendiri masuk lewat Pengajuan Saya.
 */
class AttendanceLeaveController extends Controller implements HasMiddleware
{
    public const ATTACHMENT_DIR = 'attendance-leaves';

    public static function middleware(): array
    {
        return [
            new Middleware('can:leaves.view', only: ['index', 'attachment']),
            new Middleware('can:leaves.create', only: ['create', 'store']),
            new Middleware('can:leaves.update', only: ['edit', 'update']),
            new Middleware('can:leaves.delete', only: ['destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $month = $this->month($request);
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        LeaveType::ensureDefaults();
        $type = array_key_exists((string) $request->input('type'), AttendanceLeave::TYPES) ? $request->input('type') : null;
        $search = $request->string('search')->trim()->value();
        $status = in_array($request->input('status'), [ApprovalFlow::PENDING, ApprovalFlow::APPROVED, ApprovalFlow::REJECTED, ApprovalFlow::CANCELLED], true)
            ? $request->input('status') : null;

        $base = AttendanceLeave::query()->overlapping($from, $to);

        $leaves = (clone $base)
            ->with(['employee:id,code,name,position', 'creator:id,name', 'leaveType:id,name', 'approvals.decider:id,name'])
            ->when($type, fn ($query) => $query->where('type', $type))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($request->filled('leave_type'), fn ($query) => $query->where('leave_type_id', $request->integer('leave_type')))
            ->when($request->filled('position'), fn ($query) => $query->whereHas('employee', fn ($q) => $q->where('job_position_id', $request->integer('position'))))
            ->when($search !== '', fn ($query) => $query->whereHas('employee', fn ($q) => $q->search($search)))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'employee' => fn ($query, $dir) => $query->orderBy(
                    Employee::select('name')->whereColumn('employees.id', 'attendance_leaves.employee_id'), $dir
                ),
                'type' => 'type',
                'date' => 'start_date',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $counts = (clone $base)->approved()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        return view('admin.attendance-leaves.index', [
            'leaves' => $leaves,
            'month' => $month,
            'counts' => $counts,
            'statusCounts' => (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'awayToday' => AttendanceLeave::query()->approved()->overlapping(today(), today())->where('is_half_day', false)->count(),
            'leaveTypes' => LeaveType::query()->orderBy('sort')->get(['id', 'name', 'category', 'is_active']),
            'positions' => \App\Models\JobPosition::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request): View
    {
        LeaveType::ensureDefaults();

        return view('admin.attendance-leaves.form', [
            'leave' => null,
            'leaveTypes' => $this->leaveTypes(null),
            'employees' => $this->employees(null),
            'selectedEmployee' => $request->integer('employee') ?: null,
            'selectedDate' => $request->input('date'),
        ]);
    }

    public function store(Request $request, RequestFactory $factory): RedirectResponse
    {
        $request->validate(['employee_id' => ['required', 'integer', TenantRule::exists('employees', 'id')]], ['employee_id.required' => 'Pilih karyawan.']);
        $this->mapLegacyType($request);
        $employee = Employee::query()->findOrFail($request->integer('employee_id'));
        $leave = $factory->leave($request, $employee, $request->user(), byAdmin: true);

        return redirect()
            ->route('admin.attendance-leaves.index', ['month' => $leave->start_date->format('Y-m')])
            ->with('success', $leave->typeLabel().' untuk '.$employee->name.' tercatat.');
    }

    /**
     * Form lama mengirim kategori (izin/sakit/cuti) tanpa jenis: pakai jenis
     * aktif pertama di kategori itu.
     */
    private function mapLegacyType(Request $request): void
    {
        if ($request->filled('leave_type_id') || ! array_key_exists((string) $request->input('type'), AttendanceLeave::TYPES)) {
            return;
        }

        LeaveType::ensureDefaults();
        $id = LeaveType::query()->active()->where('category', $request->input('type'))->orderBy('sort')->value('id');
        $request->merge(['leave_type_id' => $id]);
    }

    public function edit(AttendanceLeave $attendanceLeave): View
    {
        LeaveType::ensureDefaults();

        return view('admin.attendance-leaves.form', [
            'leave' => $attendanceLeave->load('leaveType:id,name'),
            'leaveTypes' => $this->leaveTypes($attendanceLeave),
            'employees' => $this->employees($attendanceLeave),
            'selectedEmployee' => $attendanceLeave->employee_id,
            'selectedDate' => null,
        ]);
    }

    public function update(Request $request, AttendanceLeave $attendanceLeave): RedirectResponse
    {
        $this->mapLegacyType($request);
        $data = $this->validated($request, $attendanceLeave);

        if ($request->hasFile('attachment')) {
            $old = $attendanceLeave->attachment_path;
            $data['attachment_path'] = $request->file('attachment')->store(\App\Tenancy\TenantContext::current()->storageDir(self::ATTACHMENT_DIR.'/'.now()->format('Y/m')), 'local');
        } elseif ($request->boolean('remove_attachment')) {
            $old = $attendanceLeave->attachment_path;
            $data['attachment_path'] = null;
        }

        $attendanceLeave->update($data);

        if (! empty($old)) {
            Storage::disk('local')->delete($old);
        }

        return redirect()
            ->route('admin.attendance-leaves.index', ['month' => $attendanceLeave->start_date->format('Y-m')])
            ->with('success', 'Catatan '.mb_strtolower($attendanceLeave->typeLabel()).' diperbarui.');
    }

    public function destroy(AttendanceLeave $attendanceLeave): RedirectResponse
    {
        if ($attendanceLeave->attachment_path) {
            Storage::disk('local')->delete($attendanceLeave->attachment_path);
        }

        $attendanceLeave->delete();

        return back()->with('success', 'Catatan dihapus.');
    }

    public function attachment(AttendanceLeave $attendanceLeave)
    {
        $path = $attendanceLeave->attachment_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request, ?AttendanceLeave $leave): array
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees', 'id')],
            'leave_type_id' => ['required', 'integer', TenantRule::exists('leave_types', 'id')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'attachment.mimes' => 'Lampiran harus foto (JPG/PNG/WEBP) atau PDF.',
            'attachment.max' => 'Lampiran maksimal 5 MB.',
        ]);

        $data['is_half_day'] = $request->boolean('is_half_day');
        $type = LeaveType::query()->findOrFail($data['leave_type_id']);
        $data['type'] = $type->category;
        $employee = Employee::query()->findOrFail($data['employee_id']);
        $data['days_taken'] = app(\App\Hr\LeaveBalances::class)->workdays(
            $employee, CarbonImmutable::parse($data['start_date']), CarbonImmutable::parse($data['end_date']), $data['is_half_day'],
        );

        if ($data['is_half_day'] && $data['start_date'] !== $data['end_date']) {
            throw ValidationException::withMessages(['is_half_day' => 'Setengah hari hanya untuk satu tanggal.']);
        }

        // Dua catatan untuk karyawan yang sama tidak boleh bertumpuk.
        $overlap = AttendanceLeave::query()
            ->where('employee_id', $data['employee_id'])
            ->whereIn('status', [ApprovalFlow::PENDING, ApprovalFlow::APPROVED])
            ->when($leave, fn ($query) => $query->whereKeyNot($leave->id))
            ->overlapping(CarbonImmutable::parse($data['start_date']), CarbonImmutable::parse($data['end_date']))
            ->first();

        if ($overlap) {
            throw ValidationException::withMessages([
                'start_date' => 'Sudah ada catatan '.mb_strtolower($overlap->typeLabel()).' ('.$overlap->periodLabel().') untuk karyawan ini di tanggal tersebut.',
            ]);
        }

        unset($data['attachment']);

        return $data;
    }

    protected function leaveTypes(?AttendanceLeave $leave)
    {
        return LeaveType::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $leave?->leave_type_id))
            ->orderBy('sort')
            ->get(['id', 'code', 'name', 'category', 'uses_balance', 'allow_half_day', 'requires_attachment']);
    }

    protected function employees(?AttendanceLeave $leave)
    {
        return Employee::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $leave?->employee_id))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'position']);
    }

    protected function month(Request $request): CarbonImmutable
    {
        $value = (string) $request->input('month');

        return preg_match('/^\d{4}-\d{2}$/', $value) && strtotime($value.'-01')
            ? CarbonImmutable::parse($value.'-01')
            : CarbonImmutable::today()->startOfMonth();
    }
}
