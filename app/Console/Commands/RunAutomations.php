<?php

namespace App\Console\Commands;

use App\Automation\Automations;
use App\Jobs\RunAutomation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Penjadwal otomatisasi opsional (docs/OTOMATISASI.md). Dijalankan tiap
 * 10 menit. Satu kueri membaca saklar semua klien aktif; hanya otomatisasi
 * yang menyala dan jatuh tempo yang diantrekan, jadi biayanya sebanding
 * dengan klien yang memakainya, bukan dengan jumlah klien.
 */
class RunAutomations extends Command
{
    protected $signature = 'automation:run
        {--tenant= : Hanya satu tenant (id)}
        {--only= : Hanya satu otomatisasi (auto_restock, production_planning, daily_report, ship_sla)}
        {--force : Abaikan jam dan tanda "sudah jalan hari ini"}
        {--sync : Jalankan langsung, tidak lewat antrean}';

    protected $description = 'Antrekan otomatisasi klien yang jatuh tempo (restock, perencanaan produksi, laporan harian, pengingat batas kirim)';

    public function handle(): int
    {
        $only = $this->option('only');

        if ($only !== null && ! isset(Automations::ALL[$only])) {
            $this->error("Otomatisasi tidak dikenal: {$only}");

            return self::FAILURE;
        }

        $now = now();
        $settings = DB::table('app_settings')
            ->join('tenants', 'tenants.id', '=', 'app_settings.tenant_id')
            ->where('tenants.is_active', true)
            ->whereIn('app_settings.key', Automations::scheduleKeys())
            ->when($this->option('tenant'), fn ($q, $id) => $q->where('app_settings.tenant_id', (int) $id))
            ->get(['app_settings.tenant_id', 'app_settings.key', 'app_settings.value'])
            ->groupBy('tenant_id');

        $queued = 0;

        foreach ($settings as $tenantId => $rows) {
            $values = $rows->pluck('value', 'key')->all();

            foreach (array_keys(Automations::ALL) as $automation) {
                if ($only !== null && $automation !== $only) {
                    continue;
                }

                $due = $this->option('force')
                    ? ($values[Automations::ALL[$automation][0]] ?? null) === '1'
                    : Automations::due($automation, $values, $now);

                if (! $due) {
                    continue;
                }

                $this->option('sync')
                    ? RunAutomation::dispatchSync((int) $tenantId, $automation)
                    : RunAutomation::dispatch((int) $tenantId, $automation);
                $queued++;
            }
        }

        $this->line("{$queued} otomatisasi ".($this->option('sync') ? 'dijalankan.' : 'diantrekan.'));

        return self::SUCCESS;
    }
}
