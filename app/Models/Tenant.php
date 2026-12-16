<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu klien Paketpas. Tabel ini sendiri global (tidak dibatasi tenant).
 */
class Tenant extends Model
{
    protected $fillable = ['name', 'slug', 'is_active'];

    protected $hidden = ['stock_api_token_hash'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public static function findByStockApiToken(?string $token): ?self
    {
        if ($token === null || $token === '') {
            return null;
        }

        return static::query()
            ->where('stock_api_token_hash', hash('sha256', $token))
            ->where('is_active', true)
            ->first();
    }

    /**
     * Nilai turunan untuk tampilan Next.js. Hash token API tidak pernah
     * dikirim; yang dikirim hanya penanda sudah ada atau belum.
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'stock_api_token_exists' => array_key_exists('stock_api_token_hash', $attributes)
                ? filled($attributes['stock_api_token_hash'])
                : null,
        ];
    }
}
