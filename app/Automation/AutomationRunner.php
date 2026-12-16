<?php

namespace App\Automation;

use App\Billing\ModuleAccess;
use App\Models\AppSetting;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Menjalankan satu otomatisasi untuk tenant aktif: periksa saklar klien dan
 * saklar modul pemilik SaaS, jalankan, catat hasil dan tanggalnya.
 */
class AutomationRunner
{
    public function __construct(private readonly ModuleAccess $modules) {}

    /** @return array<string, mixed>|null null = tidak dijalankan (mati / modul tertutup) */
    public function run(string $automation): ?array
    {
        if (! isset(Automations::ALL[$automation])) {
            throw new InvalidArgumentException("Otomatisasi tidak dikenal: {$automation}");
        }

        [$enabledKey, $billingModule, $handler, $daily] = Automations::ALL[$automation];
        $tenantId = TenantContext::current()->require();

        // Saklar dibaca langsung (bukan dari cache) supaya mematikan
        // otomatisasi berlaku untuk pekerjaan yang sudah terlanjur antre.
        Cache::forget(TenantContext::current()->cacheKey('app-setting.'.$enabledKey));

        if (module_setting($enabledKey) !== true) {
            return null;
        }

        // Worker antrean hidup lama: baca ulang saklar modul pemilik SaaS.
        $this->modules->forget($tenantId);

        if ($billingModule !== null && ! $this->modules->enabled($tenantId, $billingModule)) {
            // Modul tidak termasuk paket: tandai hari ini supaya penjadwal
            // tidak mengantrekannya lagi tiap 10 menit.
            if ($daily) {
                AppSetting::put(Automations::markerKey($automation), today()->toDateString());
            }

            return null;
        }

        $result = app($handler)->run();

        AppSetting::put(Automations::resultKey($automation), json_encode(['ran_at' => now()->toIso8601String()] + $result));

        if ($daily) {
            AppSetting::put(Automations::markerKey($automation), today()->toDateString());
        }

        return $result;
    }

    /** @return array<string, mixed>|null hasil terakhir */
    public static function lastResult(string $automation): ?array
    {
        $raw = AppSetting::query()->whereKey(Automations::resultKey($automation))->value('value');

        return $raw ? json_decode($raw, true) : null;
    }
}
