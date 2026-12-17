<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu kiriman massal Salin & Terbitkan Produk ke satu toko tujuan.
 * Isinya (listing_copy_items) diproses berurutan di antrean
 * (App\Jobs\Channels\ProcessListingCopyBatch).
 */
class ListingCopyBatch extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const MODE_CREATE = 'create';

    public const MODE_UPDATE = 'update';

    public const SOURCE_PAKETPAS = 'paketpas';

    public const SOURCE_ACCOUNT = 'account';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Menunggu antrean',
        self::STATUS_RUNNING => 'Diproses',
        self::STATUS_DONE => 'Selesai',
    ];

    protected static array $tenantReferences = [
        'source_account_id' => ChannelAccount::class,
        'target_account_id' => ChannelAccount::class,
    ];

    protected $fillable = [
        'mode', 'source_type', 'source_account_id', 'target_account_id', 'options', 'status',
        'total', 'succeeded', 'failed', 'skipped', 'created_by', 'started_at', 'finished_at',
    ];

    protected $appends = ['status_label', 'mode_label'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ListingCopyItem::class, 'batch_id');
    }

    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'source_account_id');
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'target_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->options ?? [], $key, $default);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }

    public function getModeLabelAttribute(): string
    {
        return $this->mode === self::MODE_UPDATE ? 'Perbarui dari master' : ($this->source_type === self::SOURCE_PAKETPAS ? 'Terbitkan dari Paketpas' : 'Salin dari toko');
    }

    /** Hitung ulang jumlah per status dari isinya. */
    public function refreshCounts(): void
    {
        $counts = $this->items()->toBase()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $pending = (int) ($counts[ListingCopyItem::STATUS_PENDING] ?? 0) + (int) ($counts[ListingCopyItem::STATUS_PROCESSING] ?? 0);

        $this->forceFill([
            'succeeded' => (int) ($counts[ListingCopyItem::STATUS_SUCCESS] ?? 0),
            'failed' => (int) ($counts[ListingCopyItem::STATUS_FAILED] ?? 0),
            'skipped' => (int) ($counts[ListingCopyItem::STATUS_SKIPPED] ?? 0),
            'status' => $pending === 0 ? self::STATUS_DONE : ($this->started_at ? self::STATUS_RUNNING : self::STATUS_QUEUED),
            'finished_at' => $pending === 0 ? ($this->finished_at ?? now()) : null,
        ])->save();
    }
}
