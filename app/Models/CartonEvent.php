<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * Satu kejadian di riwayat koli. Hanya ditambah, tidak pernah diubah.
 */
class CartonEvent extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'carton_id',
        'type',
        'reference_type',
        'reference_id',
        'user_id',
        'note',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    public function carton(): BelongsTo
    {
        return $this->belongsTo(Carton::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            Carton::EVENT_RECEIVED => 'Diterima',
            Carton::EVENT_OPENED => 'Dibuka',
            Carton::EVENT_RESEALED => 'Ditandai utuh lagi',
            Carton::EVENT_TRANSFERRED => 'Dipindah gudang',
            default => Str::headline((string) $this->type),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return ['type_label' => $this->typeLabel()];
    }
}
