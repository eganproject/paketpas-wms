<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saldo satu barang di satu lokasi rak. Hanya App\Locations\LocationLedger
 * yang menulisnya. Jumlah semua lokasi di satu gudang tidak pernah melebihi
 * saldo gudang itu; sisanya "belum ditempatkan".
 */
class LocationStock extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['warehouse_id', 'location_id', 'product_id', 'stock', 'damaged_stock'];

    protected function casts(): array
    {
        return [
            'stock' => 'integer',
            'damaged_stock' => 'integer',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'location_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
