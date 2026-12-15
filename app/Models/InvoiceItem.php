<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['invoice_id', 'description', 'quantity', 'unit_amount', 'amount'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_amount' => 'integer', 'amount' => 'integer'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
