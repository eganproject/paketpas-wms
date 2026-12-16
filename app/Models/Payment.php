<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu pembayaran (atau konfirmasi transfer) untuk invoice. Invoice baru
 * lunas setelah pembayaran dikonfirmasi: oleh admin platform untuk transfer
 * manual, atau oleh gateway untuk pembayaran otomatis kelak.
 */
class Payment extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    public const STATUS_LABELS = [
        self::PENDING => 'Menunggu konfirmasi',
        self::CONFIRMED => 'Dikonfirmasi',
        self::REJECTED => 'Ditolak',
    ];

    protected static array $tenantReferences = [
        'invoice_id' => Invoice::class,
    ];

    protected $fillable = ['invoice_id', 'gateway', 'amount', 'reference', 'external_id', 'note', 'submitted_by'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /**
     * Nilai turunan untuk tampilan Next.js (lihat ViewDataSerializer).
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return [
            'status_label' => array_key_exists('status', $this->getAttributes()) ? $this->statusLabel() : null,
        ];
    }
}
