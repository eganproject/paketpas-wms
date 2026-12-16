<?php

namespace App\Automation;

use App\Billing\ModuleAccess;
use App\Jobs\RunAutomation;
use App\Modules\Definitions\AutoRestock;
use App\Modules\Definitions\DailyReport;
use App\Modules\Definitions\ProductionPlanning;
use App\Modules\Definitions\ShipSla;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;

/**
 * Daftar otomatisasi opsional dan kapan masing-masing jatuh tempo.
 *
 * Semuanya bawaan mati (setelan *.enabled di Pengaturan Modul). Perintah
 * terjadwal `automation:run` (tiap 10 menit) membaca saklar semua klien
 * dengan SATU kueri, lalu mengantrekan pekerjaan RunAutomation hanya untuk
 * klien yang otomatisasinya menyala dan jatuh tempo. Klien yang tidak
 * menyalakan apa pun tidak menimbulkan pekerjaan sama sekali.
 */
final class Automations
{
    public const RESTOCK = 'auto_restock';

    public const PLANNING = 'production_planning';

    public const DAILY_REPORT = 'daily_report';

    public const SHIP_SLA = 'ship_sla';

    /** Restock dan perencanaan produksi berjalan sekali sehari mulai jam ini (WIB). */
    public const MORNING_HOUR = 6;

    /**
     * kode => [saklar, modul berbayar yang dibutuhkan (null = inti), pelaksana, harian?]
     * Urutan penting: perencanaan produksi diantrekan sebelum restock supaya
     * kebutuhan bahan dari draf produksi hari ini ikut dipesan.
     *
     * @var array<string, array{0: string, 1: ?string, 2: class-string<Automation>, 3: bool}>
     */
    public const ALL = [
        self::PLANNING => [ProductionPlanning::ENABLED, ModuleAccess::PRODUCTION, ProductionPlanner::class, true],
        self::RESTOCK => [AutoRestock::ENABLED, ModuleAccess::PURCHASING, RestockPlanner::class, true],
        self::DAILY_REPORT => [DailyReport::ENABLED, null, DailyReportSender::class, true],
        self::SHIP_SLA => [ShipSla::ENABLED, null, ShipSlaNotifier::class, false],
    ];

    /** Tanggal terakhir otomatisasi harian selesai (Y-m-d), di app_settings. */
    public static function markerKey(string $automation): string
    {
        return "automation.last_run.{$automation}";
    }

    /** Ringkasan hasil terakhir (JSON), di app_settings. */
    public static function resultKey(string $automation): string
    {
        return "automation.last_result.{$automation}";
    }

    /**
     * Apakah otomatisasi ini perlu dijalankan sekarang, dari nilai mentah
     * app_settings satu klien.
     *
     * @param  array<string, ?string>  $values  kunci => nilai
     */
    public static function due(string $automation, array $values, Carbon $now): bool
    {
        [$enabledKey, , , $daily] = self::ALL[$automation];

        if (($values[$enabledKey] ?? null) !== '1') {
            return false;
        }

        if (! $daily) {
            return true;
        }

        if (($values[self::markerKey($automation)] ?? null) === $now->toDateString()) {
            return false;
        }

        $hour = $automation === self::DAILY_REPORT
            ? (int) ($values[DailyReport::HOUR] ?? 7)
            : self::MORNING_HOUR;

        return $now->hour >= $hour;
    }

    /** Semua kunci app_settings yang dibaca penjadwal. */
    public static function scheduleKeys(): array
    {
        $keys = [DailyReport::HOUR];

        foreach (self::ALL as $code => [$enabledKey]) {
            $keys[] = $enabledKey;
            $keys[] = self::markerKey($code);
        }

        return $keys;
    }

    /**
     * Dipanggil saat setelan disimpan: begitu otomatisasi harian dinyalakan,
     * langsung dijalankan sekali supaya hasilnya terlihat tanpa menunggu besok.
     *
     * @param  list<string>  $changed
     */
    public static function kickIfEnabled(string $automation, array $changed): void
    {
        $enabledKey = self::ALL[$automation][0];
        $tenantId = TenantContext::current()->id();

        if ($tenantId === null || ! in_array($enabledKey, $changed, true) || module_setting($enabledKey) !== true) {
            return;
        }

        RunAutomation::dispatch($tenantId, $automation)->afterCommit();
    }
}
