<?php

namespace App\Hr;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceLeave;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\HrApproval;
use App\Models\OvertimeRequest;
use App\Models\Reimbursement;
use App\Models\ShiftChangeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Persetujuan berjenjang pengajuan karyawan.
 *
 * Alur per jenis pengajuan diatur klien di Pengaturan Modul (kunci
 * hr.flow_<jenis>):
 *  - auto: langsung disetujui.
 *  - supervisor: atasan langsung saja.
 *  - hr: HR saja (pengguna berizin hr-requests.approve).
 *  - supervisor_hr: atasan langsung, lalu HR.
 *
 * Atasan = employees.supervisor_id yang punya akun login. Karyawan tanpa
 * atasan (atau atasan tanpa akun) langsung ke HR, supaya pengajuan tidak
 * pernah tersangkut tanpa penyetuju. Pengguna berizin hr-requests.approve
 * juga boleh memutus tingkat atasan (mewakili atasan yang berhalangan).
 *
 * Pengajuan yang dicatat admin atas nama karyawan langsung disetujui,
 * seperti catatan izin sebelum ada alur persetujuan.
 */
class ApprovalFlow
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const FLOW_AUTO = 'auto';

    public const FLOW_SUPERVISOR = 'supervisor';

    public const FLOW_HR = 'hr';

    public const FLOW_SUPERVISOR_HR = 'supervisor_hr';

    public const FLOWS = [
        self::FLOW_AUTO => 'Langsung disetujui',
        self::FLOW_SUPERVISOR => 'Atasan langsung',
        self::FLOW_HR => 'HR / admin',
        self::FLOW_SUPERVISOR_HR => 'Atasan langsung, lalu HR',
    ];

    /** Jenis pengajuan => label. Urutan = urutan di tampilan. */
    public const TYPES = [
        'leave' => 'Cuti & izin',
        'overtime' => 'Lembur',
        'correction' => 'Koreksi absen',
        'shift_change' => 'Tukar shift',
        'reimbursement' => 'Reimbursement',
        'loan' => 'Kasbon',
    ];

    /** @var array<string, class-string<Model&ApprovableRequest>> */
    public const MODELS = [
        'leave' => AttendanceLeave::class,
        'overtime' => OvertimeRequest::class,
        'correction' => AttendanceCorrection::class,
        'shift_change' => ShiftChangeRequest::class,
        'reimbursement' => Reimbursement::class,
        'loan' => EmployeeLoan::class,
    ];

    /** Alur bawaan bila klien belum mengatur. */
    public const DEFAULT_FLOWS = [
        'leave' => self::FLOW_SUPERVISOR_HR,
        'overtime' => self::FLOW_SUPERVISOR_HR,
        'correction' => self::FLOW_SUPERVISOR,
        'shift_change' => self::FLOW_SUPERVISOR,
        'reimbursement' => self::FLOW_SUPERVISOR_HR,
        'loan' => self::FLOW_SUPERVISOR_HR,
    ];

    /** Alias morph pendek untuk kolom hr_approvals.approvable_type. */
    public static function registerMorphMap(): void
    {
        Relation::morphMap(self::MODELS + ['loan_installment' => \App\Models\EmployeeLoanInstallment::class]);
    }

    public static function flowFor(string $type): string
    {
        $value = module_setting('hr.flow_'.$type);

        return is_string($value) && isset(self::FLOWS[$value]) ? $value : self::DEFAULT_FLOWS[$type];
    }

    /**
     * Ajukan. $byAdmin: dicatat pengguna berwenang atas nama karyawan, jadi
     * langsung disetujui.
     */
    public function submit(Model&ApprovableRequest $request, ?User $user, bool $byAdmin = false): void
    {
        DB::transaction(function () use ($request, $user, $byAdmin) {
            $request->forceFill([
                'status' => self::PENDING,
                'current_level' => 0,
                'requested_by' => $user?->id,
                'decided_at' => null,
                'rejection_reason' => null,
            ])->save();

            $steps = $byAdmin ? [] : $this->steps($request, $user);

            if ($steps === []) {
                $request->guardApprove();
                $request->approvals()->create([
                    'level' => 1,
                    'approver_kind' => HrApproval::KIND_HR,
                    'status' => self::APPROVED,
                    'decided_by' => $user?->id,
                    'decided_at' => now(),
                    'note' => $byAdmin ? 'Dicatat oleh admin' : 'Disetujui otomatis',
                ]);
                $this->finish($request);

                return;
            }

            foreach ($steps as $index => $step) {
                $request->approvals()->create($step + [
                    'level' => $index + 1,
                    'status' => $index === 0 ? self::PENDING : HrApproval::WAITING,
                ]);
            }

            $request->forceFill(['current_level' => 1])->save();
        });
    }

    /**
     * Tingkat-tingkat persetujuan untuk pengajuan ini.
     *
     * @return list<array{approver_kind: string, approver_user_id: ?int}>
     */
    public function steps(Model&ApprovableRequest $request, ?User $requester): array
    {
        $flow = self::flowFor($request::approvalType());

        if ($flow === self::FLOW_AUTO) {
            return [];
        }

        $steps = [];
        $wantsSupervisor = in_array($flow, [self::FLOW_SUPERVISOR, self::FLOW_SUPERVISOR_HR], true);
        $supervisorUserId = $wantsSupervisor ? $this->supervisorUserId($request->employee_id) : null;

        // Atasan yang mengajukan untuk dirinya sendiri tidak menyetujui dirinya.
        if ($supervisorUserId !== null && $supervisorUserId !== $requester?->id) {
            $steps[] = ['approver_kind' => HrApproval::KIND_SUPERVISOR, 'approver_user_id' => $supervisorUserId];
        }

        if ($flow === self::FLOW_HR || $flow === self::FLOW_SUPERVISOR_HR || $steps === []) {
            $steps[] = ['approver_kind' => HrApproval::KIND_HR, 'approver_user_id' => null];
        }

        return $steps;
    }

    private function supervisorUserId(int $employeeId): ?int
    {
        $supervisorId = Employee::query()->whereKey($employeeId)->value('supervisor_id');

        return $supervisorId
            ? Employee::query()->whereKey($supervisorId)->where('is_active', true)->value('user_id')
            : null;
    }

    /** Pengguna ini boleh memutus tingkat yang sedang berjalan. */
    public function canDecide(Model&ApprovableRequest $request, User $user): bool
    {
        if (! $request->isPending()) {
            return false;
        }

        $step = $request->relationLoaded('approvals')
            ? $request->approvals->firstWhere('status', self::PENDING)
            : $request->approvals()->where('status', self::PENDING)->first();

        if (! $step || $this->isOwnRequest($request, $user)) {
            return false;
        }

        return $user->can('hr-requests.approve')
            || ($step->approver_kind === HrApproval::KIND_SUPERVISOR && $step->approver_user_id === $user->id);
    }

    private function isOwnRequest(Model $request, User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return false;
        }

        $employee = $request->relationLoaded('employee') ? $request->employee : Employee::query()->find($request->employee_id);

        return $employee !== null && $employee->user_id === $user->id;
    }

    public function approve(Model&ApprovableRequest $request, User $user, ?string $note = null): void
    {
        DB::transaction(function () use ($request, $user, $note) {
            $this->lock($request);
            $step = $this->currentStep($request, $user);

            $next = $request->approvals()->where('status', HrApproval::WAITING)->orderBy('level')->first();

            if (! $next) {
                // Tingkat terakhir: periksa dulu sebelum menandai apa pun.
                $request->guardApprove();
            }

            $step->forceFill(['status' => self::APPROVED, 'decided_by' => $user->id, 'decided_at' => now(), 'note' => $note])->save();

            if ($next) {
                $next->forceFill(['status' => self::PENDING])->save();
                $request->forceFill(['current_level' => $next->level])->save();

                return;
            }

            $this->finish($request);
        });
    }

    public function reject(Model&ApprovableRequest $request, User $user, string $reason): void
    {
        DB::transaction(function () use ($request, $user, $reason) {
            $this->lock($request);
            $step = $this->currentStep($request, $user);

            $step->forceFill(['status' => self::REJECTED, 'decided_by' => $user->id, 'decided_at' => now(), 'note' => $reason])->save();
            $request->approvals()->where('status', HrApproval::WAITING)->update(['status' => self::CANCELLED]);
            $request->forceFill([
                'status' => self::REJECTED,
                'decided_at' => now(),
                'rejection_reason' => $reason,
            ])->save();
        });
    }

    /**
     * Batalkan: pengaju membatalkan pengajuannya yang belum diputus, atau
     * admin mencabut pengajuan yang sudah disetujui.
     */
    public function cancel(Model&ApprovableRequest $request, User $user, ?string $reason = null): void
    {
        DB::transaction(function () use ($request, $user, $reason) {
            $this->lock($request);

            if (! in_array($request->status, [self::PENDING, self::APPROVED], true)) {
                throw ValidationException::withMessages(['status' => 'Pengajuan ini sudah '.mb_strtolower($request->statusLabel()).'.']);
            }

            $wasApproved = $request->isApproved();

            $request->approvals()->whereIn('status', [self::PENDING, HrApproval::WAITING])->update(['status' => self::CANCELLED]);
            $request->forceFill([
                'status' => self::CANCELLED,
                'decided_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            if ($wasApproved) {
                $request->onRevoked();
            }
        });
    }

    private function finish(Model&ApprovableRequest $request): void
    {
        $request->forceFill(['status' => self::APPROVED, 'decided_at' => now()])->save();
        $request->onApproved();
    }

    private function lock(Model $request): void
    {
        $fresh = $request->newQuery()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
        $request->setRawAttributes($fresh->getAttributes(), true);
        $request->unsetRelation('approvals');
    }

    private function currentStep(Model&ApprovableRequest $request, User $user): HrApproval
    {
        if (! $this->canDecide($request, $user)) {
            throw ValidationException::withMessages([
                'status' => $request->isPending()
                    ? 'Kamu tidak berwenang memutus pengajuan ini di tingkat sekarang.'
                    : 'Pengajuan ini sudah '.mb_strtolower($request->statusLabel()).'.',
            ]);
        }

        return $request->approvals()->where('status', self::PENDING)->firstOrFail();
    }

    /**
     * Tingkat persetujuan yang menunggu pengguna ini.
     *
     * @return Builder<HrApproval>
     */
    public static function awaiting(User $user): Builder
    {
        $isHr = $user->can('hr-requests.approve');

        return HrApproval::query()
            ->where('status', self::PENDING)
            ->where(function (Builder $query) use ($user, $isHr) {
                $query->where(fn (Builder $q) => $q->where('approver_kind', HrApproval::KIND_SUPERVISOR)->where('approver_user_id', $user->id));

                if ($isHr) {
                    $query->orWhere('approver_kind', HrApproval::KIND_HR);
                }
            });
    }
}
