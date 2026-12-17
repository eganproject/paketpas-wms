<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu perubahan saldo di satu lokasi rak (kartu stok lokasi).
 * quantity bertanda: positif masuk ke lokasi, negatif keluar.
 */
class LocationMovement extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'warehouse_id', 'location_id', 'product_id', 'bucket', 'quantity', 'balance_after',
        'reference_type', 'reference_id', 'description', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'location_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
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
            'reference_url' => $reference ? self::referenceUrl($reference) : null,
        ];
    }

    /** Alamat admin dokumen sumber, bila dokumennya punya halaman. */
    public static function referenceUrl(Model $reference): ?string
    {
        $route = match (true) {
            $reference instanceof Inbound => 'admin.inbounds.show',
            $reference instanceof Outbound => 'admin.outbounds.show',
            $reference instanceof ReturnReceipt => 'admin.returns.show',
            $reference instanceof StockAdjustment => 'admin.adjustments.show',
            $reference instanceof StockOpname => 'admin.opnames.show',
            $reference instanceof DamagedDisposal => 'admin.disposals.show',
            $reference instanceof StockTransfer => 'admin.transfers.show',
            $reference instanceof LocationMove => 'admin.location-moves.show',
            default => null,
        };

        return $route && \Illuminate\Support\Facades\Route::has($route) ? route($route, $reference, false) : null;
    }
}
