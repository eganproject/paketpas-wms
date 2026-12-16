<?php

namespace App\Hr;

use App\Models\HrApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daftar pengajuan lintas jenis (cuti, lembur, koreksi, tukar shift,
 * reimbursement, kasbon) dalam satu bentuk untuk tampilan.
 */
class RequestPresenter
{
    /** Relasi tambahan per jenis untuk ringkasan. */
    private const WITH = [
        'leave' => ['leaveType:id,name'],
        'overtime' => [],
        'correction' => [],
        'shift_change' => ['fromShift:id,name,start_time,end_time', 'toShift:id,name,start_time,end_time'],
        'reimbursement' => ['type:id,name'],
        'loan' => [],
    ];

    public function __construct(private readonly ApprovalFlow $flow)
    {
    }

    /**
     * Gabungan id pengajuan semua jenis (UNION ALL), terbaru dulu.
     *
     * @param  list<string>  $types
     * @param  callable(Builder, string): void  $filter  filter per jenis
     */
    public function union(array $types, callable $filter): \Illuminate\Database\Query\Builder
    {
        $queries = collect($types)->map(function (string $type) use ($filter) {
            $class = ApprovalFlow::MODELS[$type];
            $query = $class::query();
            $filter($query, $type);

            return $query->toBase()
                ->select(['id', 'employee_id', 'status', 'created_at'])
                ->selectRaw('? as request_type', [$type]);
        });

        $union = $queries->shift();
        $queries->each(fn ($query) => $union->unionAll($query));

        return DB::query()->fromSub($union, 'r');
    }

    /**
     * Muat model dari baris union (request_type, id), urutan tetap.
     *
     * @param  iterable<object>  $rows
     * @return Collection<int, Model&ApprovableRequest>
     */
    public function hydrate(iterable $rows): Collection
    {
        $rows = collect($rows);
        $loaded = $rows->groupBy('request_type')->map(function (Collection $group, string $type) {
            $class = ApprovalFlow::MODELS[$type];

            return $class::query()
                ->with(array_merge([
                    'employee:id,code,name,position,supervisor_id,user_id',
                    'approvals.decider:id,name',
                    'approvals.approver:id,name',
                    'requester:id,name',
                ], self::WITH[$type]))
                ->whereIn('id', $group->pluck('id'))
                ->get()
                ->keyBy('id');
        });

        return $rows->map(fn ($row) => $loaded->get($row->request_type)?->get($row->id))->filter()->values();
    }

    /**
     * @param  Collection<int, Model&ApprovableRequest>  $requests
     * @return list<array<string, mixed>>
     */
    public function present(Collection $requests, User $user): array
    {
        return $requests->map(fn (Model $request) => $this->one($request, $user))->values()->all();
    }

    /** @return array<string, mixed> */
    public function one(Model $request, User $user): array
    {
        /** @var Model&ApprovableRequest $request */
        $type = $request::approvalType();
        $isHr = $user->can('hr-requests.approve');
        $own = $request->employee?->user_id === $user->id;

        return [
            'key' => $type.':'.$request->getKey(),
            'type' => $type,
            'type_label' => ApprovalFlow::TYPES[$type],
            'id' => $request->getKey(),
            'code' => $request->getAttribute('code'),
            'employee' => $request->employee ? $request->employee->only(['id', 'code', 'name', 'position']) : null,
            'summary' => $request->approvalSummary(),
            'reason' => $request->getAttribute('reason') ?? $request->getAttribute('description'),
            'status' => $request->status,
            'status_label' => $request->statusLabel(),
            'status_tone' => $request->statusTone(),
            'rejection_reason' => $request->rejection_reason,
            'created_at' => $request->created_at?->toIso8601String(),
            'decided_at' => $request->decided_at?->toIso8601String(),
            'requested_by' => $request->requester?->name,
            'has_attachment' => filled($request->getAttribute('attachment_path') ?? $request->getAttribute('receipt_path')),
            'attachment_url' => filled($request->getAttribute('attachment_path') ?? $request->getAttribute('receipt_path'))
                ? '/admin/hr-requests/'.$type.'/'.$request->getKey().'/attachment' : null,
            'details' => $this->details($type, $request),
            'approvals' => $request->approvals->map(fn (HrApproval $step) => [
                'level' => $step->level,
                'kind_label' => $step->kindLabel(),
                'status' => $step->status,
                'status_label' => $step->statusLabel(),
                'approver' => $step->approver?->name,
                'decided_by' => $step->decider?->name,
                'decided_at' => $step->decided_at?->toIso8601String(),
                'note' => $step->note,
            ])->values()->all(),
            'can_decide' => $this->flow->canDecide($request, $user),
            'can_cancel' => ($request->isPending() && ($own || $isHr)) || ($request->isApproved() && $isHr && $type !== 'loan'),
        ];
    }

    /** Kolom khusus per jenis untuk tabel & panel detail. */
    private function details(string $type, Model $r): array
    {
        $date = fn ($value) => $value?->format('Y-m-d');
        $shift = fn ($s) => $s ? $s->name.' '.$s->timeRange() : 'Libur';

        return match ($type) {
            'leave' => [
                'date' => $date($r->start_date),
                'start_date' => $date($r->start_date),
                'end_date' => $date($r->end_date),
                'period_label' => $r->periodLabel(),
                'days' => $r->days(),
                'is_half_day' => $r->is_half_day,
                'leave_type' => $r->typeLabel(),
                'category' => $r->type,
            ],
            'overtime' => [
                'date' => $date($r->date),
                'time_range' => substr($r->start_time, 0, 5).'–'.substr($r->end_time, 0, 5),
                'planned_minutes' => $r->planned_minutes,
                'approved_minutes' => $r->approved_minutes,
                'duration_label' => OvertimeCalculator::durationLabel($r->minutes()),
                'compensation' => $r->compensation,
                'compensation_label' => \App\Models\OvertimeRequest::COMPENSATIONS[$r->compensation] ?? $r->compensation,
            ],
            'correction' => [
                'date' => $date($r->date),
                'check_in' => $r->check_in ? substr($r->check_in, 0, 5) : null,
                'check_out' => $r->check_out ? substr($r->check_out, 0, 5) : null,
            ],
            'shift_change' => [
                'date' => $date($r->date),
                'from' => $shift($r->fromShift),
                'to' => $shift($r->toShift),
            ],
            'reimbursement' => [
                'date' => $date($r->expense_date),
                'type' => $r->type?->name,
                'amount' => $r->amount,
                'approved_amount' => $r->approved_amount,
                'payable_amount' => $r->payableAmount(),
                'payout' => $r->payout,
                'payout_label' => \App\Models\Reimbursement::PAYOUTS[$r->payout] ?? $r->payout,
                'pay_status_label' => $r->payStatusLabel(),
                'paid_at' => $r->paid_at?->toIso8601String(),
                'payroll_run_id' => $r->payroll_run_id,
            ],
            'loan' => [
                'date' => $date($r->created_at),
                'kind_label' => \App\Models\EmployeeLoan::KINDS[$r->kind] ?? $r->kind,
                'principal' => $r->principal,
                'installments' => $r->installments,
                'installment_amount' => $r->installment_amount,
                'start_period' => $r->start_period,
            ],
            default => [],
        };
    }

    /**
     * Tingkat persetujuan yang menunggu pengguna ini, dimuat dengan
     * pengajuannya.
     *
     * @return Collection<int, Model&ApprovableRequest>
     */
    public function awaiting(User $user, ?string $type = null, int $limit = 200): Collection
    {
        $steps = ApprovalFlow::awaiting($user)
            ->when($type, fn ($query) => $query->where('approvable_type', $type))
            ->orderBy('created_at')
            ->limit($limit)
            ->get(['approvable_type', 'approvable_id']);

        return $this->hydrate($steps->map(fn (HrApproval $step) => (object) [
            'request_type' => $step->approvable_type,
            'id' => $step->approvable_id,
        ]))->filter(fn (Model $request) => $this->flow->canDecide($request, $user))->values();
    }

    /** @return Model&ApprovableRequest */
    public static function find(string $type, int $id): Model
    {
        abort_unless(isset(ApprovalFlow::MODELS[$type]), 404);

        return ApprovalFlow::MODELS[$type]::query()->with('employee')->findOrFail($id);
    }

    /** Jenis yang terbuka untuk tenant ini (reimbursement & kasbon butuh modulnya). */
    public static function availableTypes(): array
    {
        $claims = \App\Billing\ModuleAccess::active(\App\Billing\ModuleAccess::HR_CLAIMS);

        return collect(array_keys(ApprovalFlow::TYPES))
            ->reject(fn (string $type) => ! $claims && in_array($type, ['reimbursement', 'loan'], true))
            ->values()->all();
    }
}
