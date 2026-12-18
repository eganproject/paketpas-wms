<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DamagedDisposalItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'damaged_disposal_id',
        'product_id',
        'quantity',
        'replaced_quantity',
        'rejected_quantity',
        'cancelled_quantity',
        'note',
        'lot_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'replaced_quantity' => 'integer',
            'rejected_quantity' => 'integer',
            'cancelled_quantity' => 'integer',
        ];
    }

    /** Unit yang dikirim ke pemasok tetapi belum diganti maupun ditolak. */
    public function outstandingQuantity(): int
    {
        return max(0, $this->quantity - $this->replaced_quantity - $this->rejected_quantity - $this->cancelled_quantity);
    }

    /** @return array<string, mixed> Nilai turunan untuk tampilan Next.js. */
    public function frontendAttributes(): array
    {
        return ['outstanding_quantity' => $this->outstandingQuantity()];
    }

    public function disposal(): BelongsTo
    {
        return $this->belongsTo(DamagedDisposal::class, 'damaged_disposal_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Batch asal yang dikeluarkan (modul Batch & Kedaluwarsa), kosong = menurut metode. */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(StockLot::class, 'lot_id');
    }
}
