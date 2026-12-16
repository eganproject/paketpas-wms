<?php

namespace App\Hr;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceLeave;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\Reimbursement;
use App\Models\ReimbursementType;
use App\Models\ShiftChangeRequest;
use App\Models\User;
use App\Services\Attendance\ScheduleResolver;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Membuat pengajuan karyawan dari form, dipakai halaman admin (atas nama
 * karyawan, langsung disetujui) dan Pengajuan Saya (lewat alur persetujuan).
 * Aturan bisnis ada di sini supaya keduanya selalu sama.
 */
class RequestFactory
{
    public const ATTACHMENT_DIR = 'hr-requests';

    public function __construct(
        private readonly ApprovalFlow $flow,
        private readonly LeaveBalances $balances,
    ) {
    }

    /** Cuti/izin/sakit. */
    public function leave(Request $request, Employee $employee, User $user, bool $byAdmin): AttendanceLeave
    {
        LeaveType::ensureDefaults();

        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', TenantRule::exists('leave_types', 'id')->where('is_active', true)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['boolean'],
            'reason' => [$byAdmin ? 'nullable' : 'required', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'leave_type_id.required' => 'Pilih jenis cuti/izin.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'reason.required' => 'Tulis alasannya.',
            'attachment.mimes' => 'Lampiran harus foto (JPG/PNG/WEBP) atau PDF.',
            'attachment.max' => 'Lampiran maksimal 5 MB.',
        ]);

        $type = LeaveType::query()->findOrFail($data['leave_type_id']);
        $start = CarbonImmutable::parse($data['start_date']);
        $end = CarbonImmutable::parse($data['end_date']);
        $half = $request->boolean('is_half_day');

        if ($half && ! $start->isSameDay($end)) {
            throw ValidationException::withMessages(['is_half_day' => 'Setengah hari hanya untuk satu tanggal.']);
        }
        if ($half && ! $type->allow_half_day) {
            throw ValidationException::withMessages(['is_half_day' => "{$type->name} tidak bisa setengah hari."]);
        }
        if ($start->diffInDays($end) > 120) {
            throw ValidationException::withMessages(['end_date' => 'Rentang paling lama 120 hari.']);
        }

        $days = $this->balances->workdays($employee, $start, $end, $half);

        if ($days <= 0) {
            throw ValidationException::withMessages(['start_date' => 'Tidak ada hari kerja di tanggal tersebut (libur atau tanpa jadwal).']);
        }
        if ($type->max_days_per_request && $days > $type->max_days_per_request) {
            throw ValidationException::withMessages(['end_date' => "{$type->name} paling lama {$type->max_days_per_request} hari kerja per pengajuan."]);
        }
        if (! $byAdmin && $type->min_notice_days > 0 && $start->lessThan(CarbonImmutable::today()->addDays($type->min_notice_days))) {
            throw ValidationException::withMessages(['start_date' => "{$type->name} diajukan paling lambat {$type->min_notice_days} hari sebelumnya."]);
        }
        if (! $byAdmin && $type->requires_attachment && ! $request->hasFile('attachment')) {
            throw ValidationException::withMessages(['attachment' => "{$type->name} wajib melampirkan bukti."]);
        }

        $overlap = AttendanceLeave::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', [ApprovalFlow::PENDING, ApprovalFlow::APPROVED])
            ->overlapping($start, $end)
            ->first();

        if ($overlap) {
            throw ValidationException::withMessages([
                'start_date' => 'Sudah ada '.mb_strtolower($overlap->typeLabel()).' ('.$overlap->periodLabel().', '.mb_strtolower($overlap->statusLabel()).') di tanggal tersebut.',
            ]);
        }

        if (! $byAdmin && $type->uses_balance && module_setting('leave.balance_enabled') && ! module_setting('leave.allow_negative')) {
            $balance = $this->balances->one($employee, $type, (int) $start->format('Y'), CarbonImmutable::create((int) $start->format('Y'), 12, 31));
            $available = $balance['remaining'] - $balance['pending'];

            if ($days > $available + 0.001) {
                throw ValidationException::withMessages([
                    'leave_type_id' => "Saldo {$type->name} tidak cukup: sisa ".\App\Payroll\PayslipCalculator::number(max(0, $available))
                        .' hari (setelah pengajuan yang menunggu), diajukan '.\App\Payroll\PayslipCalculator::number($days).' hari.',
                ]);
            }
        }

        return DB::transaction(function () use ($request, $employee, $user, $byAdmin, $data, $type, $half, $days) {
            $leave = new AttendanceLeave([
                'employee_id' => $employee->id,
                'type' => $type->category,
                'leave_type_id' => $type->id,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'is_half_day' => $half,
                'days_taken' => $days,
                'reason' => $data['reason'] ?? null,
                'attachment_path' => $this->storeAttachment($request->file('attachment')),
                'created_by' => $user->id,
            ]);
            $leave->setRelation('leaveType', $type);
            $this->flow->submit($leave, $user, $byAdmin);

            return $leave;
        });
    }

    public function overtime(Request $request, Employee $employee, User $user, bool $byAdmin): OvertimeRequest
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'compensation' => ['required', Rule::in(array_keys(OvertimeRequest::COMPENSATIONS))],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'start_time.date_format' => 'Isi jam mulai, mis. 17:00.',
            'end_time.date_format' => 'Isi jam selesai, mis. 20:00.',
            'reason.required' => 'Tulis pekerjaan yang dilemburkan.',
        ]);

        $minutes = OvertimeRequest::minutesBetween($data['start_time'], $data['end_time']);
        $max = (float) module_setting('overtime.max_hours_per_day');

        if ($minutes <= 0) {
            throw ValidationException::withMessages(['end_time' => 'Jam selesai harus setelah jam mulai.']);
        }
        if ($max > 0 && $minutes > $max * 60) {
            throw ValidationException::withMessages(['end_time' => 'Lembur paling lama '.\App\Payroll\PayslipCalculator::number($max).' jam sehari.']);
        }
        if (! $byAdmin && CarbonImmutable::parse($data['date'])->lessThan(CarbonImmutable::today()->subDays(31))) {
            throw ValidationException::withMessages(['date' => 'Lembur lebih dari 31 hari lalu tidak bisa diajukan lagi.']);
        }
        if ($data['compensation'] === 'leave' && ! \App\Models\LeaveType::query()->active()->where('system_key', \App\Models\LeaveType::SYSTEM_COMPENSATION)->exists()) {
            throw ValidationException::withMessages(['compensation' => 'Jenis cuti pengganti lembur belum aktif. Aktifkan di Jenis Cuti.']);
        }

        $exists = OvertimeRequest::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $data['date'])
            ->whereIn('status', [ApprovalFlow::PENDING, ApprovalFlow::APPROVED])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['date' => 'Sudah ada pengajuan lembur di tanggal ini. Batalkan dulu bila ingin mengubahnya.']);
        }

        return DB::transaction(function () use ($employee, $user, $byAdmin, $data, $minutes) {
            $overtime = new OvertimeRequest($data + ['employee_id' => $employee->id, 'planned_minutes' => $minutes]);
            $this->flow->submit($overtime, $user, $byAdmin);

            return $overtime;
        });
    }

    public function correction(Request $request, Employee $employee, User $user, bool $byAdmin): AttendanceCorrection
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'check_in' => ['nullable', 'date_format:H:i', 'required_without:check_out'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'date.before_or_equal' => 'Koreksi hanya untuk hari ini atau sebelumnya.',
            'check_in.required_without' => 'Isi jam masuk atau jam pulang.',
            'reason.required' => 'Tulis alasan koreksi, mis. lupa absen pulang.',
        ]);

        $maxDays = (int) module_setting('hr.correction_max_days');

        if (! $byAdmin && CarbonImmutable::parse($data['date'])->lessThan(CarbonImmutable::today()->subDays($maxDays))) {
            throw ValidationException::withMessages(['date' => "Koreksi paling lama {$maxDays} hari ke belakang. Minta admin bila lebih lama."]);
        }

        $exists = AttendanceCorrection::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $data['date'])
            ->where('status', ApprovalFlow::PENDING)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['date' => 'Masih ada koreksi yang menunggu persetujuan di tanggal ini.']);
        }

        return DB::transaction(function () use ($request, $employee, $user, $byAdmin, $data) {
            $correction = new AttendanceCorrection([
                'employee_id' => $employee->id,
                'date' => $data['date'],
                'check_in' => $data['check_in'] ?? null,
                'check_out' => $data['check_out'] ?? null,
                'reason' => $data['reason'],
                'attachment_path' => $this->storeAttachment($request->file('attachment')),
            ]);
            $this->flow->submit($correction, $user, $byAdmin);

            return $correction;
        });
    }

    public function shiftChange(Request $request, Employee $employee, User $user, bool $byAdmin): ShiftChangeRequest
    {
        $data = $request->validate([
            'date' => ['required', 'date', $byAdmin ? 'nullable' : 'after_or_equal:today'],
            'to_shift_id' => ['nullable', 'integer', TenantRule::exists('work_shifts', 'id')->where('is_active', true)],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'date.after_or_equal' => 'Tukar shift hanya untuk hari ini atau setelahnya.',
            'reason.required' => 'Tulis alasannya.',
        ]);

        $date = CarbonImmutable::parse($data['date']);
        $current = ScheduleResolver::forDay($employee, $date)['shift'];
        $to = $data['to_shift_id'] ?? null;

        if ((int) ($current?->id) === (int) $to) {
            throw ValidationException::withMessages(['to_shift_id' => 'Shift yang diminta sama dengan jadwal sekarang.']);
        }

        if (ShiftChangeRequest::query()->where('employee_id', $employee->id)->whereDate('date', $data['date'])->where('status', ApprovalFlow::PENDING)->exists()) {
            throw ValidationException::withMessages(['date' => 'Masih ada tukar shift yang menunggu persetujuan di tanggal ini.']);
        }

        return DB::transaction(function () use ($employee, $user, $byAdmin, $data, $current, $to) {
            $change = new ShiftChangeRequest([
                'employee_id' => $employee->id,
                'date' => $data['date'],
                'from_shift_id' => $current?->id,
                'to_shift_id' => $to,
                'reason' => $data['reason'],
            ]);
            $this->flow->submit($change, $user, $byAdmin);

            return $change;
        });
    }

    public function reimbursement(Request $request, Employee $employee, User $user, bool $byAdmin): Reimbursement
    {
        ReimbursementType::ensureDefaults();

        $data = $request->validate([
            'reimbursement_type_id' => ['required', 'integer', TenantRule::exists('reimbursement_types', 'id')->where('is_active', true)],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:1', 'max:999999999'],
            'description' => ['required', 'string', 'max:500'],
            'payout' => ['nullable', Rule::in(array_keys(Reimbursement::PAYOUTS))],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'reimbursement_type_id.required' => 'Pilih jenis reimbursement.',
            'expense_date.before_or_equal' => 'Tanggal pengeluaran tidak boleh di masa depan.',
            'description.required' => 'Tulis keperluannya.',
        ]);

        $type = ReimbursementType::query()->findOrFail($data['reimbursement_type_id']);

        if (! $byAdmin && $type->requires_receipt && ! $request->hasFile('receipt')) {
            throw ValidationException::withMessages(['receipt' => "{$type->name} wajib melampirkan bukti/nota."]);
        }
        if ($type->per_claim_limit !== null && (float) $data['amount'] > $type->per_claim_limit) {
            throw ValidationException::withMessages(['amount' => 'Melebihi batas per klaim '.\App\Payroll\PayslipCalculator::rupiah($type->per_claim_limit).'.']);
        }

        // Tanpa modul penggajian, reimbursement dibayar langsung.
        $payout = \App\Billing\ModuleAccess::active(\App\Billing\ModuleAccess::PAYROLL) ? ($data['payout'] ?? 'payroll') : 'direct';

        return DB::transaction(function () use ($request, $employee, $user, $byAdmin, $data, $payout) {
            $claim = new Reimbursement([
                'code' => Reimbursement::nextCode(),
                'employee_id' => $employee->id,
                'reimbursement_type_id' => $data['reimbursement_type_id'],
                'expense_date' => $data['expense_date'],
                'amount' => $data['amount'],
                'description' => $data['description'],
                'payout' => $payout,
                'receipt_path' => $this->storeAttachment($request->file('receipt')),
            ]);
            $this->flow->submit($claim, $user, $byAdmin);

            return $claim;
        });
    }

    public function loan(Request $request, Employee $employee, User $user, bool $byAdmin): EmployeeLoan
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(EmployeeLoan::KINDS))],
            'principal' => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'installments' => ['required', 'integer', 'min:1', 'max:60'],
            'start_period' => ['required', 'date_format:Y-m'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'start_period.date_format' => 'Pilih bulan cicilan pertama.',
            'reason.required' => 'Tulis keperluannya.',
        ]);

        if (! $byAdmin && $data['start_period'] < CarbonImmutable::today()->format('Y-m')) {
            throw ValidationException::withMessages(['start_period' => 'Cicilan pertama paling cepat bulan ini.']);
        }

        if (! $byAdmin && EmployeeLoan::query()->where('employee_id', $employee->id)->where('status', ApprovalFlow::PENDING)->exists()) {
            throw ValidationException::withMessages(['principal' => 'Masih ada pengajuan kasbon yang menunggu persetujuan.']);
        }

        return DB::transaction(function () use ($employee, $user, $byAdmin, $data) {
            $loan = new EmployeeLoan($data + [
                'code' => EmployeeLoan::nextCode(),
                'employee_id' => $employee->id,
                'installment_amount' => round((float) $data['principal'] / (int) $data['installments']),
            ]);
            $this->flow->submit($loan, $user, $byAdmin);

            return $loan;
        });
    }

    public function storeAttachment(?UploadedFile $file): ?string
    {
        return $file?->store(TenantContext::current()->storageDir(self::ATTACHMENT_DIR.'/'.now()->format('Y/m')), 'local');
    }
}
