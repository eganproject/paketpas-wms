<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hasil dokumen Rakit Ulang: barang layak jual yang terbentuk dari bahan
 * stok karantina. Boleh SKU yang sama dengan bahannya, boleh SKU lain.
 */
class DamagedDisposalOutput extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'damaged_disposal_id',
        'product_id',
        'quantity',
        'note',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    public function disposal(): BelongsTo
    {
        return $this->belongsTo(DamagedDisposal::class, 'damaged_disposal_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
