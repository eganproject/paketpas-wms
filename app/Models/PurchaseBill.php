<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tagihan pemasok (utang usaha). Baris tagihan diambil dari barang PO yang
 * sudah diterima dan belum ditagih, dengan harga PO, supaya nilai persediaan
 * dan utang selalu cocok. Ongkir, pajak, dan diskon dicatat di kepala tagihan.
 */
class PurchaseBill extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_UNPAID => 'Belum Dibayar',
        self::STATUS_PARTIAL => 'Dibayar Sebagian',
        self::STATUS_PAID => 'Lunas',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    public const PAYMENT_METHODS = [
        'transfer' => 'Transfer bank',
        'cash' => 'Tunai',
        'other' => 'Lainnya',
    ];

    protected $fillable = [
        'code', 'supplier_id', 'purchase_order_id', 'invoice_number', 'date', 'due_date',
        'shipping_cost', 'tax', 'discount', 'note', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'float',
            'shipping_cost' => 'float',
            'tax' => 'float',
            'discount' => 'float',
            'total' => 'float',
            'paid_amount' => 'float',
            'cancelled_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseBillItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class)->orderBy('date')->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function outstanding(): float
    {
        return $this->status === self::STATUS_CANCELLED ? 0.0 : max(0, round($this->total - $this->paid_amount, 2));
    }

    public function isOverdue(): bool
    {
        return $this->outstanding() > 0 && $this->due_date !== null && $this->due_date->lt(today());
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function recalculate(): void
    {
        $subtotal = round((float) $this->items()->sum('amount'), 2);
        $total = round($subtotal + $this->shipping_cost + $this->tax - $this->discount, 2);

        $this->forceFill(['subtotal' => $subtotal, 'total' => $total])->save();
    }

    public function refreshPaymentStatus(): void
    {
        if ($this->status === self::STATUS_CANCELLED) {
            return;
        }

        $paid = round((float) $this->payments()->whereNull('voided_at')->sum('amount'), 2);
        $status = $paid <= 0 ? self::STATUS_UNPAID : ($paid + 0.005 >= $this->total ? self::STATUS_PAID : self::STATUS_PARTIAL);

        $this->forceFill(['paid_amount' => $paid, 'status' => $status])->save();
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'status_label' => $this->statusLabel(),
            'outstanding' => $this->outstanding(),
            'is_overdue' => $this->isOverdue(),
        ];
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term) {
            $query->whereLike('code', "%{$term}%")
                ->orWhereLike('invoice_number', "%{$term}%")
                ->orWhereHas('supplier', fn (Builder $query) => $query->whereLike('name', "%{$term}%"));
        }));
    }

    protected static function codePrefix(): string
    {
        return 'BILL-'.now()->format('Ym').'-';
    }
}
