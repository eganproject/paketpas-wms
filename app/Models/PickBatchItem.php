<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris daftar ambil: barang di satu lokasi, urut jalur ambil.
 * Lokasi kosong = barang yang belum ditempatkan di rak (atau modul Lokasi Rak mati).
 */
class PickBatchItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['pick_batch_id', 'product_id', 'location_id', 'location_code', 'sequence', 'quantity', 'picked_quantity', 'short_quantity'];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'quantity' => 'integer',
            'picked_quantity' => 'integer',
            'short_quantity' => 'integer',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PickBatch::class, 'pick_batch_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class);
    }

    /** Unit yang masih harus diambil (belum diambil dan belum dinyatakan kurang). */
    public function remaining(): int
    {
        return max(0, $this->quantity - $this->picked_quantity - $this->short_quantity);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['remaining' => $this->remaining()];
    }
}
