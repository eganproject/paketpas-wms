<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Hr\ApprovalFlow;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/**
 * Pengajuan mandiri karyawan dan alur persetujuannya (bagian modul Absensi).
 */
class HrRequests extends ModuleDefinition
{
    public function key(): string
    {
        return 'hr';
    }

    public function label(): string
    {
        return 'Pengajuan & Persetujuan Karyawan';
    }

    public function description(): string
    {
        return 'Siapa yang menyetujui cuti, lembur, koreksi absen, tukar shift, reimbursement, dan kasbon, serta apa yang boleh diajukan karyawan sendiri.';
    }

    public function order(): int
    {
        return 71;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::ATTENDANCE;
    }

    public function viewAbility(): string
    {
        return 'attendance-settings.view';
    }

    public function settingsAbility(): string
    {
        return 'attendance-settings.update';
    }

    public function settings(): array
    {
        $flows = collect(ApprovalFlow::TYPES)->map(fn (string $label, string $type) => Setting::select('hr.flow_'.$type, $label, ApprovalFlow::FLOWS)
            ->default(ApprovalFlow::DEFAULT_FLOWS[$type])
            ->section('Alur persetujuan')
            ->help($type === 'reimbursement' || $type === 'loan' ? 'Berlaku bila modul Reimbursement & Kasbon aktif.' : 'Karyawan tanpa atasan langsung (atau atasannya tanpa akun) langsung ke HR.'))
            ->values()->all();

        return [
            Setting::boolean('hr.self_service', 'Karyawan boleh mengajukan sendiri')
                ->default(true)
                ->section('Pengajuan mandiri')
                ->help('Karyawan yang akunnya terhubung ke data karyawan bisa membuka menu Pengajuan Saya: cuti, lembur, koreksi absen, tukar shift, reimbursement, kasbon, dan slip gajinya.'),
            Setting::integer('hr.correction_max_days', 'Koreksi absen paling lama')
                ->default(7)->min(1)->max(90)->suffix('hari ke belakang')
                ->section('Pengajuan mandiri')
                ->help('Karyawan hanya bisa mengajukan koreksi untuk tanggal sejauh ini ke belakang. Admin tidak dibatasi.'),
            Setting::boolean('hr.payslip_self_service', 'Karyawan bisa melihat slip gajinya')
                ->default(true)
                ->section('Pengajuan mandiri')
                ->help('Hanya slip dari proses gaji yang sudah disetujui.'),
            ...$flows,
        ];
    }
}
