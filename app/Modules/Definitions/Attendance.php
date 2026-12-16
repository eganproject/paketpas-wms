<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Models\AppSetting;
use App\Models\Employee;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Absensi & Karyawan (modul berbayar). */
class Attendance extends ModuleDefinition
{
    public function key(): string
    {
        return 'attendance';
    }

    public function label(): string
    {
        return 'Absensi';
    }

    public function description(): string
    {
        return 'Aturan absen dari HP dan mesin absen.';
    }

    public function order(): int
    {
        return 70;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::ATTENDANCE;
    }

    /** Sama dengan halaman Lokasi & Mesin Absen yang sudah ada. */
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
        return [
            Setting::boolean(AppSetting::ATTENDANCE_REQUIRE_SELFIE, 'Absen dari HP wajib selfie')
                ->default(true)
                ->help('Tanpa foto, absen dari HP ditolak.'),
            Setting::boolean(AppSetting::ATTENDANCE_ALLOW_OUTSIDE, 'Terima absen di luar radius lokasi')
                ->default(false)
                ->help('Bila menyala, absen di luar radius tetap diterima tetapi diberi tanda.'),
            Setting::select(AppSetting::ATTENDANCE_DEFAULT_METHOD, 'Metode absen karyawan baru', Employee::METHODS)
                ->default(Employee::METHOD_BOTH)
                ->help('Pilihan awal saat menambah karyawan; tetap bisa diubah per karyawan.'),
        ];
    }
}
