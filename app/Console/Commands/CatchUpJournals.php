<?php

namespace App\Console\Commands;

use App\Accounting\AutoJournal;
use App\Billing\ModuleAccess;
use App\Models\AppSetting;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * Menyambungkan saklar modul Akuntansi dengan isi jurnalnya.
 *
 * Selama modul Akuntansi tertutup tidak ada jurnal yang dibuat. Begitu modul
 * itu terbuka (dari dashboard pemilik, ganti paket, atau langganan aktif
 * lagi), semua dokumen yang terjadi selama tertutup harus ikut dijurnal,
 * kalau tidak Laba Rugi dan Neraca bolong. Perintah ini, dijadwalkan tiap
 * 5 menit, memeriksa setiap klien:
 *
 *  - modul terbuka dan belum pernah dibuat ulang sejak terakhir terbuka:
 *    jurnal otomatis dibuat ulang penuh (AutoJournal::rebuild, idempoten,
 *    jurnal umum buatan pengguna tidak disentuh);
 *  - modul tertutup: tandanya dihapus, supaya saat dibuka lagi dokumen
 *    selama tertutup ikut dijurnal.
 */
class CatchUpJournals extends Command
{
    protected $signature = 'accounting:catch-up {--tenant= : Hanya satu tenant (id)} {--force : Buat ulang walau sudah lengkap}';

    protected $description = 'Buat ulang jurnal otomatis klien yang modul Akuntansinya baru terbuka';

    public function handle(TenantContext $context, ModuleAccess $modules): int
    {
        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->pluck('id');

        $failed = 0;

        foreach ($tenants as $tenantId) {
            $modules->forget((int) $tenantId);

            try {
                $context->run((int) $tenantId, function () use ($modules, $tenantId) {
                    $open = $modules->enabled((int) $tenantId, ModuleAccess::ACCOUNTING);
                    $synced = AppSetting::query()->where('key', AutoJournal::SYNCED_SETTING)->value('value');

                    if (! $open) {
                        if ($synced !== null) {
                            AppSetting::put(AutoJournal::SYNCED_SETTING, null);
                        }

                        return;
                    }

                    if ($synced !== null && ! $this->option('force')) {
                        return;
                    }

                    $count = app(AutoJournal::class)->rebuild();
                    $this->line("tenant {$tenantId}: {$count} dokumen dijurnal ulang.");
                });
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("tenant {$tenantId}: {$e->getMessage()}");
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
