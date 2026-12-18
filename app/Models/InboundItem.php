<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboundItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'inbound_id',
        'product_id',
        'quantity',
        'carton_quantity',
        'units_per_carton',
        'loose_quantity',
        'damaged_quantity',
        'note',
        'location_id',
        'lot_code',
        'expiry_date',
        'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'carton_quantity' => 'integer',
            'units_per_carton' => 'integer',
            'loose_quantity' => 'integer',
            'damaged_quantity' => 'integer',
            'expiry_date' => 'date:Y-m-d',
            'unit_cost' => 'float',
        ];
    }

    /**
     * Unit yang benar-benar layak jual dari kiriman ini.
     *
     * quantity adalah jumlah yang diterima seluruhnya; yang rusak adalah bagian
     * darinya, bukan tambahan di luarnya — sama seperti pada penerimaan retur.
     */
    public function goodQuantity(): int
    {
        return max(0, $this->quantity - $this->damaged_quantity);
    }

    /**
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return ['good_quantity' => $this->goodQuantity()];
    }

    public function hasDamaged(): bool
    {
        return $this->damaged_quantity > 0;
    }

    public function inbound(): BelongsTo
    {
        return $this->belongsTo(Inbound::class);
    }

    /** Baris ini diterima per koli (punya kode QR per koli setelah disetujui). */
    public function isCartonized(): bool
    {
        return $this->carton_quantity > 0 && $this->units_per_carton > 0;
    }

    public function cartons(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Carton::class)->orderBy('sequence');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Lokasi rak tujuan barang layak jual (modul Lokasi Rak). */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'location_id');
    }
}
