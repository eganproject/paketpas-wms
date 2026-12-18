<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Saldo satu batch (lot) satu barang di satu gudang. Hanya
 * App\Lots\LotLedger yang menulis saldonya. Jumlah semua batch satu barang
 * di satu gudang tidak pernah melebihi saldo gudang itu; sisanya
 * "tanpa batch". Lihat docs/BATCH-KEDALUWARSA.md.
 */
class StockLot extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_NEAR = 'near';

    public const STATUS_OK = 'ok';

    public const STATUS_NONE = 'none';

    public const STATUS_LABELS = [
        self::STATUS_EXPIRED => 'Kedaluwarsa',
        self::STATUS_NEAR => 'Segera kedaluwarsa',
        self::STATUS_OK => 'Aman',
        self::STATUS_NONE => 'Tanpa tanggal',
    ];

    protected $fillable = [
        'warehouse_id', 'product_id', 'lot_code', 'expiry_date', 'received_at', 'unit_cost',
        'stock', 'damaged_stock', 'source_type', 'source_id',
    ];

    protected $appends = ['expiry_status', 'expiry_status_label', 'days_to_expiry'];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'received_at' => 'datetime',
            'unit_cost' => 'float',
            'stock' => 'integer',
            'damaged_stock' => 'integer',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockLotMovement::class, 'lot_id');
    }

    /** Sisa hari sampai kedaluwarsa (negatif = sudah lewat), null bila tanpa tanggal. */
    public function daysToExpiry(): ?int
    {
        if (! $this->expiry_date) {
            return null;
        }

        return (int) Carbon::today()->diffInDays(Carbon::parse($this->expiry_date)->startOfDay(), false);
    }

    public function expiryStatus(?int $nearDays = null): string
    {
        $days = $this->daysToExpiry();

        if ($days === null) {
            return self::STATUS_NONE;
        }

        // Hari kedaluwarsa itu sendiri sudah tidak layak kirim.
        if ($days <= 0) {
            return self::STATUS_EXPIRED;
        }

        return $days <= ($nearDays ?? \App\Lots\LotLedger::nearExpiryDays()) ? self::STATUS_NEAR : self::STATUS_OK;
    }

    public function isExpired(): bool
    {
        return $this->expiryStatus() === self::STATUS_EXPIRED;
    }

    public function getExpiryStatusAttribute(): string
    {
        return $this->expiryStatus();
    }

    public function getExpiryStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->expiryStatus()];
    }

    public function getDaysToExpiryAttribute(): ?int
    {
        return $this->daysToExpiry();
    }

    /** Batch yang kedaluwarsa paling lambat $days hari lagi (termasuk yang sudah lewat). */
    public function scopeExpiringWithin($query, int $days)
    {
        return $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', Carbon::today()->addDays($days)->toDateString());
    }

    public function scopeWithStock($query)
    {
        return $query->where(fn ($q) => $q->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0));
    }
}
