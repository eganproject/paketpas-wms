<?php

namespace App\Models;

use App\Hr\ApprovalFlow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu tingkat persetujuan satu pengajuan karyawan.
 */
class HrApproval extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const KIND_SUPERVISOR = 'supervisor';

    public const KIND_HR = 'hr';

    public const WAITING = 'waiting';

    public const SKIPPED = 'skipped';

    protected $fillable = [
        'approvable_type', 'approvable_id', 'level', 'approver_kind', 'approver_user_id',
        'status', 'decided_by', 'decided_at', 'note',
    ];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'level' => 'integer'];
    }

    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function kindLabel(): string
    {
        return $this->approver_kind === self::KIND_SUPERVISOR ? 'Atasan langsung' : 'HR';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::WAITING => 'Menunggu tingkat sebelumnya',
            ApprovalFlow::PENDING => 'Menunggu',
            ApprovalFlow::APPROVED => 'Disetujui',
            ApprovalFlow::REJECTED => 'Ditolak',
            self::SKIPPED => 'Dilewati',
            default => 'Dibatalkan',
        };
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'kind_label' => array_key_exists('approver_kind', $attributes) ? $this->kindLabel() : null,
            'status_label' => array_key_exists('status', $attributes) ? $this->statusLabel() : null,
        ];
    }
}
