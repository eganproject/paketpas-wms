<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris putaway / pindah lokasi. Lokasi kosong = "belum ditempatkan". */
class LocationMoveItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['location_move_id', 'product_id', 'from_location_id', 'to_location_id', 'bucket', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(LocationMove::class, 'location_move_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'to_location_id');
    }
}
