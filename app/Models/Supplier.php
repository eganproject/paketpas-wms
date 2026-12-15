<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use \App\Tenancy\BelongsToTenant;

    use GeneratesDocumentCode;

    protected $fillable = [
        'code',
        'name',
        'contact_name',
        'phone',
        'email',
        'address',
        'note',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function inbounds(): HasMany
    {
        return $this->hasMany(Inbound::class);
    }

    /** Dokumen barang rusak, termasuk retur ke pemasok yang masih ditunggu. */
    public function disposals(): HasMany
    {
        return $this->hasMany(DamagedDisposal::class);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->whereLike('name', "%{$term}%")
                    ->orWhereLike('code', "%{$term}%")
                    ->orWhereLike('contact_name', "%{$term}%")
                    ->orWhereLike('phone', "%{$term}%");
            });
        });
    }

    /**
     * Kode pemasok berikutnya, contoh: SUP-0007.
     */
    protected static function codePrefix(): string
    {
        return 'SUP-';
    }
}
