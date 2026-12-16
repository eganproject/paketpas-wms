<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutboundItem extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'outbound_id',
        'product_id',
        'quantity',
        'scanned_quantity',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'scanned_quantity' => 'integer',
        ];
    }

    public function outbound(): BelongsTo
    {
        return $this->belongsTo(Outbound::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isFullyScanned(): bool
    {
        return $this->scanned_quantity >= $this->quantity;
    }

    /**
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return [
            'is_fully_scanned' => $this->isFullyScanned(),
            'remaining_to_scan' => $this->remainingToScan(),
        ];
    }

    public function remainingToScan(): int
    {
        return max(0, $this->quantity - $this->scanned_quantity);
    }
}
