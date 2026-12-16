<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/**
 * Kebijakan cuti dan lembur (bagian modul Absensi).
 */
class Leave extends ModuleDefinition
{
    public const ACCRUALS = [
        'annual' => 'Penuh di awal tahun',
        'monthly' => 'Bertambah tiap bulan (1/12)',
    ];

    public const ROUNDINGS = [
        'none' => 'Tidak dibulatkan',
        '15' => 'Ke bawah per 15 menit',
        '30' => 'Ke bawah per 30 menit',
        '60' => 'Ke bawah per jam',
    ];

    public function key(): string
    {
        return 'leave';
    }

    public function label(): string
    {
        return 'Cuti & Lembur';
    }

    public function description(): string
    {
        return 'Hak dan saldo cuti tahunan, sisa cuti, cuti bersama, serta aturan menghitung lembur.';
    }

    public function order(): int
    {
        return 72;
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
        return [
            Setting::boolean('leave.balance_enabled', 'Pakai saldo cuti')
                ->default(true)->section('Saldo cuti')
                ->help('Jenis cuti yang memakai saldo (mis. Cuti Tahunan) dicek sisanya saat disetujui. Matikan bila belum ingin membatasi.'),
            Setting::integer('leave.eligible_months', 'Hak cuti tahunan mulai setelah')
                ->default(12)->min(0)->max(24)->suffix('bulan bekerja')->section('Saldo cuti')->requires('leave.balance_enabled')
                ->help('UU 13/2003 Pasal 79: setelah 12 bulan bekerja terus-menerus. Di tahun hak itu mulai, hak dihitung prorata sisa bulan.'),
            Setting::select('leave.accrual', 'Cara hak cuti tahunan bertambah', self::ACCRUALS)
                ->default('annual')->section('Saldo cuti')->requires('leave.balance_enabled'),
            Setting::decimal('leave.carry_over_max', 'Sisa cuti boleh dibawa ke tahun berikutnya')
                ->default(0)->min(0)->max(365)->suffix('hari')->section('Saldo cuti')->requires('leave.balance_enabled')
                ->help('0 = sisa cuti hangus di akhir tahun.'),
            Setting::integer('leave.carry_over_expiry_month', 'Sisa cuti bawaan berlaku sampai akhir bulan ke')
                ->default(6)->min(0)->max(12)->section('Saldo cuti')->requires('leave.balance_enabled')
                ->help('Mis. 6 = sampai 30 Juni. 0 = berlaku sepanjang tahun.'),
            Setting::boolean('leave.allow_negative', 'Boleh cuti melebihi saldo')
                ->default(false)->section('Saldo cuti')->requires('leave.balance_enabled'),
            Setting::boolean('leave.collective_deducts', 'Cuti bersama memotong cuti tahunan')
                ->default(true)->section('Saldo cuti')->requires('leave.balance_enabled')
                ->help('Hari libur yang ditandai cuti bersama mengurangi saldo cuti tahunan karyawan yang terjadwal kerja di hari itu.'),

            Setting::boolean('overtime.require_request', 'Lembur hanya dibayar bila diajukan & disetujui')
                ->default(true)->section('Lembur')
                ->help('Mati: tap pulang setelah jam pulang (dan hadir di hari libur) otomatis dihitung lembur.'),
            Setting::boolean('overtime.cap_to_actual', 'Batasi lembur sesuai tap absen')
                ->default(true)->section('Lembur')
                ->help('Lembur disetujui 3 jam tetapi tap pulang hanya 1 jam lewat jam pulang: yang dibayar 1 jam.'),
            Setting::integer('overtime.min_minutes', 'Lembur minimal dihitung')
                ->default(30)->min(0)->max(240)->suffix('menit')->section('Lembur'),
            Setting::select('overtime.rounding', 'Pembulatan lembur', self::ROUNDINGS)
                ->default('30')->section('Lembur'),
            Setting::decimal('overtime.max_hours_per_day', 'Lembur maksimal per hari kerja')
                ->default(4)->min(0)->max(24)->suffix('jam')->section('Lembur')
                ->help('PP 35/2021: paling lama 4 jam sehari dan 18 jam seminggu. Pengajuan yang melebihi ditolak. 0 = tanpa batas.'),
            Setting::decimal('overtime.leave_hours_per_day', 'Jam lembur untuk 1 hari cuti pengganti')
                ->default(8)->min(1)->max(24)->suffix('jam')->section('Lembur')
                ->help('Lembur yang diajukan sebagai cuti pengganti menambah saldo Cuti Pengganti Lembur.'),
        ];
    }
}
