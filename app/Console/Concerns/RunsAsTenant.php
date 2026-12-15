<?php

namespace App\Console\Concerns;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Perintah konsol yang membaca/menulis data klien berjalan sebagai satu
 * tenant: --tenant=ID, atau otomatis tenant satu-satunya bila baru ada satu.
 * Signature perintah wajib memuat {--tenant= : ...}.
 */
trait RunsAsTenant
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $option = $input->getOption('tenant');

        if ($option !== null) {
            $tenantId = Tenant::query()->whereKey((int) $option)->value('id');

            if ($tenantId === null) {
                $this->error("Tenant {$option} tidak ditemukan.");

                return self::FAILURE;
            }
        } else {
            $ids = Tenant::query()->orderBy('id')->limit(2)->pluck('id');

            if ($ids->count() !== 1) {
                $this->error('Ada lebih dari satu tenant (atau belum ada). Pilih dengan --tenant=ID.');

                return self::FAILURE;
            }

            $tenantId = $ids->first();
        }

        return TenantContext::current()->run((int) $tenantId, fn () => parent::execute($input, $output));
    }
}
