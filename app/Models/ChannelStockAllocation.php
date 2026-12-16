<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\ChecksTenantReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jatah stok satu SKU di satu toko; mengalahkan jatah bawaan toko. */
class ChannelStockAllocation extends Model
{
    use BelongsToTenant;
    use ChecksTenantReferences;

    public const MODE_PERCENT = 'percent';

    public const MODE_FIXED = 'fixed';

    public const MODES = [self::MODE_PERCENT, self::MODE_FIXED];

    protected static array $tenantReferences = [
        'channel_account_id' => ChannelAccount::class,
        'product_id' => Product::class,
    ];

    protected $fillable = ['channel_account_id', 'product_id', 'mode', 'value'];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return ['description' => self::describe($this->mode, $this->value)];
    }

    public static function describe(?string $mode, ?int $value): string
    {
        return match ($mode) {
            self::MODE_PERCENT => $value.'% stok tersedia',
            self::MODE_FIXED => 'Tetap '.number_format((int) $value, 0, ',', '.').' unit',
            default => 'Ikut sisa',
        };
    }
}
