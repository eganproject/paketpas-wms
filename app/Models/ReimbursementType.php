<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Jenis reimbursement (kesehatan, transport, ...) dengan batasnya. */
class ReimbursementType extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['name', 'per_claim_limit', 'annual_limit', 'requires_receipt', 'is_taxable', 'is_active'];

    /** @var list<array<string, mixed>> */
    public const DEFAULTS = [
        ['name' => 'Kesehatan', 'requires_receipt' => true],
        ['name' => 'Transport & Perjalanan Dinas', 'requires_receipt' => true],
        ['name' => 'Pulsa & Internet', 'requires_receipt' => false],
        ['name' => 'Lain-lain', 'requires_receipt' => true],
    ];

    protected function casts(): array
    {
        return [
            'per_claim_limit' => 'float',
            'annual_limit' => 'float',
            'requires_receipt' => 'boolean',
            'is_taxable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public static function ensureDefaults(): void
    {
        if (static::query()->exists()) {
            return;
        }

        foreach (self::DEFAULTS as $type) {
            static::create($type + ['is_taxable' => false, 'is_active' => true]);
        }
    }

    public function reimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class);
    }
}
