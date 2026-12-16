<?php

namespace App\Jobs;

use App\Automation\AutomationRunner;
use App\Jobs\Concerns\TenantAwareJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Satu otomatisasi untuk satu klien (lihat App\Automation\Automations).
 * Unik per (tenant, otomatisasi): jadwal dan tombol simpan setelan tidak
 * bisa menjalankan dua salinan bersamaan.
 */
class RunAutomation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;
    use TenantAwareJob;

    public int $tries = 2;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(int $tenantId, public string $automation)
    {
        $this->forTenant($tenantId);
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->automation;
    }

    public function process(AutomationRunner $runner): void
    {
        $runner->run($this->automation);
    }
}
