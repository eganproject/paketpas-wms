<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Akun di bagan akun klien.
 */
class Account extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const TYPES = [
        'asset' => 'Aset',
        'liability' => 'Kewajiban',
        'equity' => 'Ekuitas',
        'revenue' => 'Pendapatan',
        'expense' => 'Beban',
    ];

    protected $fillable = ['code', 'name', 'type', 'system_key', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /** Saldo normal di debit (aset, beban) atau kredit (kewajiban, ekuitas, pendapatan). */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'type_label' => self::TYPES[$this->type] ?? $this->type,
            'is_system' => $this->system_key !== null,
        ];
    }
}
