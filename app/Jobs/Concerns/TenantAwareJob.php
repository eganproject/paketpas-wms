<?php

namespace App\Jobs\Concerns;

use App\Models\Tenant;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use LogicException;

/**
 * Pekerjaan antrean yang menyentuh data klien WAJIB membawa tenant_id.
 *
 * Worker antrean tidak punya pengguna login, jadi tenant tidak bisa ditebak:
 * pekerjaan tanpa tenant_id ditolak (gagal, tidak diulang). Tenant yang
 * sudah dihapus/nonaktif membuat pekerjaannya dibuang diam-diam.
 *
 * Pemakai mengisi tenant lewat forTenant() di konstruktor dan menulis
 * logikanya di process(); handle() disediakan di sini. Model jangan ikut
 * diserialisasi (SerializesModels memuat ulang model SEBELUM tenant
 * dipasang, jadi hasilnya kosong): bawa id-nya saja.
 */
trait TenantAwareJob
{
    public ?int $tenantId = null;

    protected function forTenant(int $tenantId): void
    {
        $context = TenantContext::current();
        $current = $context->id();

        // Kode yang berjalan untuk tenant A tidak boleh mengantrekan pekerjaan tenant B.
        if ($current !== null && $current !== $tenantId && ! $context->isBypassed()) {
            throw new LogicException('Tidak boleh mengantrekan pekerjaan untuk tenant lain.');
        }

        $this->tenantId = $tenantId;
    }

    public function handle(): void
    {
        if (! is_int($this->tenantId) || $this->tenantId < 1) {
            $e = new MissingTenantException('Pekerjaan '.static::class.' ditolak: tidak membawa tenant_id.');

            if ($this->job !== null) {
                $this->fail($e);

                return;
            }

            throw $e;
        }

        $active = Tenant::query()->whereKey($this->tenantId)->where('is_active', true)->exists();

        if (! $active) {
            if ($this->job !== null) {
                $this->delete();
            }

            return;
        }

        TenantContext::current()->run($this->tenantId, fn () => app()->call([$this, 'process']));
    }
}
