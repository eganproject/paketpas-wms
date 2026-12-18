<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riwayat status & catatan satu klaim. */
class MarketplaceClaimEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['marketplace_claim_id', 'from_status', 'to_status', 'note', 'user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'to_label' => $this->to_status ? (MarketplaceClaim::STATUSES[$this->to_status] ?? $this->to_status) : null,
        ];
    }
}
