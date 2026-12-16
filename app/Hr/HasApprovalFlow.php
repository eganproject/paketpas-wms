<?php

namespace App\Hr;

use App\Models\Employee;
use App\Models\HrApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Kolom dan relasi bersama semua pengajuan karyawan (cuti, lembur, koreksi
 * absen, tukar shift, reimbursement, kasbon). Alurnya di ApprovalFlow.
 *
 * Model pemakai wajib punya kolom: employee_id, status, current_level,
 * requested_by, decided_at, rejection_reason.
 */
trait HasApprovalFlow
{
    public static function statusLabels(): array
    {
        return [
            ApprovalFlow::PENDING => 'Menunggu',
            ApprovalFlow::APPROVED => 'Disetujui',
            ApprovalFlow::REJECTED => 'Ditolak',
            ApprovalFlow::CANCELLED => 'Dibatalkan',
        ];
    }

    public function initializeHasApprovalFlow(): void
    {
        $this->mergeCasts(['decided_at' => 'datetime', 'current_level' => 'integer']);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvals(): MorphMany
    {
        return $this->morphMany(HrApproval::class, 'approvable')->orderBy('level');
    }

    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        return $query->when($status, fn (Builder $query) => $query->where($this->getTable().'.status', $status));
    }

    public function isPending(): bool
    {
        return $this->status === ApprovalFlow::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === ApprovalFlow::APPROVED;
    }

    public function statusLabel(): string
    {
        return static::statusLabels()[$this->status] ?? (string) $this->status;
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            ApprovalFlow::APPROVED => 'success',
            ApprovalFlow::REJECTED => 'danger',
            ApprovalFlow::CANCELLED => 'neutral',
            default => 'warning',
        };
    }

    /** Nilai turunan bersama untuk tampilan Next.js. */
    protected function approvalFrontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return array_key_exists('status', $attributes) ? [
            'status_label' => $this->statusLabel(),
            'status_tone' => $this->statusTone(),
            'request_type' => static::approvalType(),
            'request_type_label' => ApprovalFlow::TYPES[static::approvalType()] ?? static::approvalType(),
            'summary' => $this->approvalSummary(),
        ] : [];
    }

    /** Hook: dipanggil di dalam transaksi saat tingkat terakhir menyetujui. */
    public function onApproved(): void {}

    /** Hook: pengajuan yang sudah disetujui dibatalkan admin. */
    public function onRevoked(): void {}

    /** Pemeriksaan sebelum disetujui; lempar ValidationException bila tidak boleh. */
    public function guardApprove(): void {}
}
