<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jejak perubahan Pengaturan Modul: siapa, kapan, dari nilai apa ke apa. */
class ModuleSettingChange extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['module', 'key', 'old_value', 'new_value', 'user_id', 'ip_address'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
