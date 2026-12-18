<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu perubahan saldo satu batch (kartu stok batch). quantity bertanda:
 * positif masuk, negatif keluar.
 */
class StockLotMovement extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'lot_id', 'warehouse_id', 'product_id', 'bucket', 'quantity', 'balance_after', 'unit_cost',
        'reference_type', 'reference_id', 'description', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'balance_after' => 'integer',
            'unit_cost' => 'float',
        ];
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(StockLot::class, 'lot_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        $reference = $this->relationLoaded('reference') ? $this->getRelation('reference') : null;

        return [
            'reference_code' => $reference?->getAttribute('code'),
            'reference_url' => $reference ? LocationMovement::referenceUrl($reference) : null,
        ];
    }
}
