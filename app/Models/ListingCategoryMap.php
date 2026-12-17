<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Kategori sumber (kategori teks Paketpas, atau kategori toko sumber) →
 * kategori toko tujuan per marketplace, plus nilai atribut kategori tujuan
 * yang dipakai untuk semua produk dari sumber itu.
 *
 * source_key: "paketpas:{kategori}", "shopee:{id}", "tiktok_shop:{id}".
 * attributes: [{id, name, values: [{id?, name}]}].
 */
class ListingCategoryMap extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'source_key', 'source_label', 'target_channel', 'target_category_id', 'target_category_name', 'attributes', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['attributes' => 'array'];
    }

    public static function find(string $sourceKey, string $channel): ?self
    {
        return static::query()->where('source_key', $sourceKey)->where('target_channel', $channel)->first();
    }
}
