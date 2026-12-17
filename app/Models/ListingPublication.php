<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Produk toko yang isinya berasal dari data barang Paketpas (diterbitkan
 * lewat Salin & Terbitkan Produk). content_hash = sidik isi terakhir yang
 * dikirim; berbeda dengan isi master sekarang berarti "berubah sejak terbit".
 */
class ListingPublication extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
    ];

    protected $fillable = ['channel_account_id', 'external_product_id', 'source_ref', 'title', 'content_hash', 'synced_at'];

    protected function casts(): array
    {
        return ['synced_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }
}
