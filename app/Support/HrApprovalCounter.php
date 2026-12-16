<?php

namespace App\Support;

use App\Hr\ApprovalFlow;

/**
 * Jumlah pengajuan karyawan yang menunggu keputusan pengguna ini (badge menu
 * Persetujuan HR). Satu query hitung, sekali per permintaan.
 */
class HrApprovalCounter
{
    public static function waiting(): int
    {
        $attributes = request()->attributes;

        if (! $attributes->has('hr-approval.waiting')) {
            $user = auth()->user();
            $attributes->set('hr-approval.waiting', $user ? ApprovalFlow::awaiting($user)->count() : 0);
        }

        return $attributes->get('hr-approval.waiting');
    }
}
