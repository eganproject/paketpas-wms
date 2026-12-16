<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Penerimaan barang dari PO. Berlaku saat disimpan: bahan baku masuk kartu
 * stok bahan, barang jadi masuk lewat Barang Masuk yang dibuat otomatis.
 */
class PurchaseReceipt extends Model
{
    use \App\Models\Concerns\BelongsToWarehouse;
    use \App\Tenancy\BelongsToTenant;
    use GeneratesDocumentCode;

    protected $fillable = ['code', 'purchase_order_id', 'date', 'delivery_note', 'note', 'user_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'total' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReceiptItem::class);
    }

    public function inbound(): HasOne
    {
        return $this->hasOne(Inbound::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function codePrefix(): string
    {
        return 'GR-'.now()->format('Ym').'-';
    }
}
