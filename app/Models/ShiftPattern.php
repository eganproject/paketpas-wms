<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pola shift berulang, mis. 2 pagi, 2 siang, 2 malam, 2 libur (putaran 8
 * hari). Hari ke-1 putaran jatuh pada employees.pattern_start_date.
 */
class ShiftPattern extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const MAX_CYCLE_DAYS = 31;

    protected $fillable = ['name', 'cycle', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['cycle' => 'array', 'is_active' => 'boolean'];
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /** Id jam kerja pada tanggal ini (null = libur). */
    public function shiftIdOn(CarbonInterface $date, CarbonInterface $start): ?int
    {
        $cycle = array_values($this->cycle ?? []);
        $length = count($cycle);

        if ($length === 0) {
            return null;
        }

        $offset = (int) $start->copy()->startOfDay()->diffInDays($date->copy()->startOfDay(), false);
        $index = (($offset % $length) + $length) % $length;
        $value = $cycle[$index] ?? null;

        return $value ? (int) $value : null;
    }

    /** @return list<int> */
    public function shiftIds(): array
    {
        return collect($this->cycle ?? [])->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function frontendAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'cycle_days' => array_key_exists('cycle', $attributes) ? count($this->cycle ?? []) : null,
        ];
    }
}
