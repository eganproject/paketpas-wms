<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat tindakan admin platform (global, bukan milik tenant): klien
 * dibuat/diubah/dinonaktifkan, modul dinyalakan/dimatikan, paket diganti,
 * pembayaran dikonfirmasi, dsb. Hanya dibaca di halaman admin platform.
 */
class PlatformAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'client_tenant_id');
    }
}
