<?php

namespace App\Hr;

/**
 * Pengajuan karyawan yang lewat ApprovalFlow. Lihat HasApprovalFlow.
 */
interface ApprovableRequest
{
    /** Kunci jenis: leave, overtime, correction, shift_change, reimbursement, loan. */
    public static function approvalType(): string;

    /** Satu baris ringkasan untuk kotak persetujuan, mis. "Cuti Tahunan 2 hari (3–4 Des)". */
    public function approvalSummary(): string;

    public function onApproved(): void;

    public function onRevoked(): void;

    public function guardApprove(): void;
}
