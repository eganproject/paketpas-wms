<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Koli yang discan pada dokumen pindah stok. Unitnya sudah termasuk di
 * baris barang dokumen; baris ini hanya menandai koli mana yang ikut pindah.
 */
class StockTransferCarton extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['stock_transfer_id', 'carton_id'];

    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    public function carton(): BelongsTo
    {
        return $this->belongsTo(Carton::class);
    }
}
