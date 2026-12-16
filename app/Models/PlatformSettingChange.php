<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jejak perubahan pengaturan platform: kunci, aksi, pengubah. Tanpa nilai. */
class PlatformSettingChange extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_SET = 'set';

    public const ACTION_CLEARED = 'cleared';

    protected $fillable = ['key', 'action', 'user_id', 'ip_address'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScopes();
    }
}
