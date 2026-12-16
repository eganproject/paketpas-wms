<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Jenis cuti & izin milik klien, mis. Cuti Tahunan, Sakit dengan surat
 * dokter, Cuti Menikah. Kategori menentukan statusnya di absensi dan
 * perlakuannya di gaji (izin ikut setelan potongan izin; cuti & sakit dibayar).
 */
class LeaveType extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const SYSTEM_ANNUAL = 'annual';

    public const SYSTEM_COMPENSATION = 'compensation';

    protected $fillable = [
        'code', 'name', 'category', 'uses_balance', 'annual_quota', 'requires_attachment',
        'allow_half_day', 'max_days_per_request', 'min_notice_days', 'system_key', 'is_active', 'sort',
    ];

    /**
     * Jenis bawaan klien baru. Hak hari mengikuti UU 13/2003 Pasal 79 & 93
     * (diubah UU 6/2023): cuti tahunan 12 hari, menikah 3, menikahkan anak 2,
     * khitan/baptis anak 2, istri melahirkan/keguguran 2, keluarga serumah
     * meninggal 1, keluarga inti meninggal 2; cuti melahirkan 3 bulan.
     *
     * @var list<array<string, mixed>>
     */
    public const DEFAULTS = [
        ['code' => 'CT', 'name' => 'Cuti Tahunan', 'category' => 'cuti', 'uses_balance' => true, 'annual_quota' => 12, 'system_key' => self::SYSTEM_ANNUAL, 'min_notice_days' => 3],
        ['code' => 'CP', 'name' => 'Cuti Pengganti Lembur', 'category' => 'cuti', 'uses_balance' => true, 'annual_quota' => 0, 'system_key' => self::SYSTEM_COMPENSATION],
        ['code' => 'SKT', 'name' => 'Sakit dengan Surat Dokter', 'category' => 'sakit', 'requires_attachment' => true],
        ['code' => 'SK', 'name' => 'Sakit tanpa Surat', 'category' => 'sakit', 'max_days_per_request' => 1],
        ['code' => 'IZ', 'name' => 'Izin (tidak dibayar)', 'category' => 'izin'],
        ['code' => 'CM', 'name' => 'Cuti Menikah', 'category' => 'cuti', 'max_days_per_request' => 3, 'allow_half_day' => false],
        ['code' => 'CMA', 'name' => 'Cuti Menikahkan Anak', 'category' => 'cuti', 'max_days_per_request' => 2, 'allow_half_day' => false],
        ['code' => 'CKA', 'name' => 'Cuti Khitan/Baptis Anak', 'category' => 'cuti', 'max_days_per_request' => 2, 'allow_half_day' => false],
        ['code' => 'CIM', 'name' => 'Cuti Istri Melahirkan/Keguguran', 'category' => 'cuti', 'max_days_per_request' => 2, 'allow_half_day' => false],
        ['code' => 'CKM', 'name' => 'Cuti Keluarga Meninggal', 'category' => 'cuti', 'max_days_per_request' => 2, 'allow_half_day' => false],
        ['code' => 'CML', 'name' => 'Cuti Melahirkan', 'category' => 'cuti', 'max_days_per_request' => 90, 'allow_half_day' => false, 'requires_attachment' => true],
    ];

    protected function casts(): array
    {
        return [
            'uses_balance' => 'boolean',
            'annual_quota' => 'float',
            'requires_attachment' => 'boolean',
            'allow_half_day' => 'boolean',
            'max_days_per_request' => 'integer',
            'min_notice_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Pastikan tenant aktif punya jenis bawaan (sekali, lalu tidak lagi). */
    public static function ensureDefaults(): void
    {
        if (static::query()->exists()) {
            return;
        }

        foreach (self::DEFAULTS as $index => $type) {
            static::create($type + [
                'uses_balance' => false,
                'annual_quota' => 0,
                'requires_attachment' => false,
                'allow_half_day' => true,
                'is_active' => true,
                'sort' => $index,
            ]);
        }
    }

    public static function annual(): ?self
    {
        return static::query()->where('system_key', self::SYSTEM_ANNUAL)->first();
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(AttendanceLeave::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function categoryLabel(): string
    {
        return AttendanceLeave::TYPES[$this->category] ?? $this->category;
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'category_label' => array_key_exists('category', $attributes) ? $this->categoryLabel() : null,
        ];
    }
}
