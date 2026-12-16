<?php

namespace App\Channels\Pricing;

/**
 * Harga satu SKU di satu toko menurut aturan, beserta batas bawahnya.
 *
 * $cost dan $floor memperlihatkan HPP: tampilkan hanya kepada pengguna
 * dengan izin fields.cost + fields.profit. $message aman untuk semua orang.
 */
final class PriceQuote
{
    public const OK = 'ok';

    /** Harga dasar dan harga tetap toko kosong: SKU ini tidak dikelola harganya. */
    public const NO_PRICE = 'no_price';

    /** HPP kosong: batas bawah tidak bisa dihitung, harga tidak dikirim. */
    public const NO_COST = 'no_cost';

    /** Harga di bawah HPP + margin minimum: ditahan, tidak dikirim. */
    public const BELOW_FLOOR = 'below_floor';

    public const SOURCE_OVERRIDE = 'override';

    public const SOURCE_RULE = 'rule';

    public const SOURCE_BASE = 'base';

    public function __construct(
        public readonly int $productId,
        public readonly string $status,
        public readonly ?float $price,
        public readonly ?float $floor,
        public readonly ?float $cost,
        public readonly string $source,
        public readonly ?string $ruleScope,
        public readonly string $currency,
    ) {}

    public function sendable(): bool
    {
        return $this->status === self::OK;
    }

    /** Harga dalam bentuk yang dikirim ke marketplace. */
    public function formattedPrice(): ?string
    {
        if ($this->price === null) {
            return null;
        }

        return ChannelPriceCalculator::decimals($this->currency) === 0
            ? (string) (int) round($this->price)
            : number_format($this->price, 2, '.', '');
    }

    /** Alasan singkat tanpa angka HPP. */
    public function message(): ?string
    {
        return match ($this->status) {
            self::NO_PRICE => 'Harga dasar belum diisi.',
            self::NO_COST => 'HPP belum diisi; harga tidak dikirim.',
            self::BELOW_FLOOR => 'Di bawah batas bawah (HPP + margin minimum); tidak dikirim.',
            default => null,
        };
    }
}
