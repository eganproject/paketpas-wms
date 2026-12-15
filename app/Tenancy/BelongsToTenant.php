<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Model yang datanya milik satu tenant (klien).
 *
 * - Semua query otomatis dibatasi ke tenant aktif (TenantScope).
 * - Baris baru otomatis diberi tenant_id tenant aktif; tanpa tenant aktif,
 *   penyimpanan ditolak.
 * - Update/hapus selalu menyertakan tenant_id di WHERE, jadi pembaruan lewat
 *   kunci (termasuk model berkunci teks seperti AppSetting) tidak bisa
 *   menyentuh baris tenant lain.
 * - tenant_id tidak boleh dipindah setelah baris dibuat.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model) {
            $current = TenantContext::current()->id();

            if ($model->getAttribute('tenant_id') === null) {
                $model->setAttribute('tenant_id', TenantContext::current()->require());

                return;
            }

            // Menulis untuk tenant lain dari dalam tenant aktif tidak diizinkan.
            if ($current !== null && (int) $model->getAttribute('tenant_id') !== $current
                && ! TenantContext::current()->isBypassed()) {
                throw new LogicException('Tidak boleh membuat data untuk tenant lain.');
            }
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('tenant_id') && $model->getOriginal('tenant_id') !== null) {
                throw new LogicException('tenant_id tidak boleh diubah.');
            }
        });
    }

    public function initializeBelongsToTenant(): void
    {
        $this->mergeGuarded(['tenant_id']);

        // Isi awal dari tenant aktif, supaya baris yang dibuat tanpa event
        // (withoutEvents, createQuietly) tetap mendapat tenant. Baris yang
        // dimuat dari database menimpa nilai ini dengan miliknya sendiri.
        if (! array_key_exists('tenant_id', $this->attributes)
            && ($tenantId = TenantContext::current()->id()) !== null) {
            $this->attributes['tenant_id'] = $tenantId;
        }
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    protected function setKeysForSaveQuery($query)
    {
        $query = parent::setKeysForSaveQuery($query);

        if ($this->getOriginal('tenant_id') !== null) {
            $query->where($this->qualifyColumn('tenant_id'), $this->getOriginal('tenant_id'));
        }

        return $query;
    }

    protected function setKeysForSelectQuery($query)
    {
        $query = parent::setKeysForSelectQuery($query);

        if ($this->getAttribute('tenant_id') !== null) {
            $query->where($this->qualifyColumn('tenant_id'), $this->getAttribute('tenant_id'));
        }

        return $query;
    }
}
