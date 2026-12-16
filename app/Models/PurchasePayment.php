<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchasePayment extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['purchase_bill_id', 'date', 'amount', 'method', 'reference', 'note', 'user_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'float',
            'voided_at' => 'datetime',
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(PurchaseBill::class, 'purchase_bill_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['method_label' => PurchaseBill::PAYMENT_METHODS[$this->method] ?? $this->method];
    }
}
