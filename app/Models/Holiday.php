<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Hari libur nasional atau cuti bersama: tidak dihitung hari kerja.
 */
class Holiday extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['date', 'name', 'is_collective_leave'];

    protected function casts(): array
    {
        return ['date' => 'date', 'is_collective_leave' => 'boolean'];
    }
}
