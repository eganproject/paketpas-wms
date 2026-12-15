<?php

namespace App\Channels\TiktokShop;

use App\Channels\Data\ChannelReturnData;
use App\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Retur TikTok Shop (/return_refund/returns/search), diporting dari Optima.
 * Hanya menerjemahkan; dokumen retur gudang disiapkan
 * App\Channels\ChannelReturnLinker.
 *
 * TikTok memfilter berdasarkan update_time, jadi perubahan retur lama ikut
 * terbaca di jendela berikutnya. Baris retur = satu per unit; dikelompokkan
 * per sku_id. Alasan TikTok berupa teks bebas, dipetakan kasar lewat kata
 * kunci (sama dengan Optima).
 */
class TiktokShopReturns
{
    /** Retur tidak jadi (ditolak/dibatalkan): barang tidak kembali. */
    public const DROPPED = ['REFUND_OR_RETURN_REQUEST_REJECT', 'RETURN_OR_REFUND_REQUEST_CANCEL'];

    public const FINAL_STATUSES = [
        'REFUND_OR_RETURN_REQUEST_REJECT',
        'RETURN_OR_REFUND_REQUEST_CANCEL',
        'RETURN_OR_REFUND_REQUEST_SUCCESS',
        'RETURN_OR_REFUND_REQUEST_COMPLETE',
    ];

    /** Pengembalian dana saja, tanpa barang dikirim balik. */
    public const REFUND_ONLY = 'REFUND';

    public const PAGE_SIZE = 50;

    public const MAX_WINDOW_DAYS = 15;

    public function __construct(private readonly TiktokShopDriver $driver) {}

    /**
     * Satu halaman retur yang berubah dalam rentang waktu (maks 15 hari).
     *
     * @return array{returns: list<ChannelReturnData>, next: ?string}
     */
    public function page(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $pageToken = null): array
    {
        $to = $to->getTimestamp() - $from->getTimestamp() > self::MAX_WINDOW_DAYS * 86400 ? $from->copy()->addDays(self::MAX_WINDOW_DAYS) : $to;

        $data = $this->driver->post($account, '/return_refund/returns/search', [
            'update_time_ge' => $from->getTimestamp(),
            'update_time_lt' => $to->getTimestamp(),
        ], array_filter([
            'page_size' => self::PAGE_SIZE,
            'sort_field' => 'update_time',
            'sort_order' => 'ASC',
            'page_token' => $pageToken ?: null,
        ]));

        $rows = $data['return_orders'] ?? $data['returns'] ?? [];
        $returns = $this->map($rows);
        $next = (string) ($data['next_page_token'] ?? '');

        return ['returns' => $returns, 'next' => $next !== '' && $rows !== [] ? $next : null];
    }

    public function detail(ChannelAccount $account, string $returnId): ?ChannelReturnData
    {
        $data = $this->driver->post($account, '/return_refund/returns/search', ['return_ids' => [$returnId]], ['page_size' => self::PAGE_SIZE]);

        foreach ($this->map($data['return_orders'] ?? $data['returns'] ?? []) as $return) {
            if ($return->returnSn === $returnId) {
                return $return;
            }
        }

        return null;
    }

    /** @return list<ChannelReturnData> */
    private function map(mixed $rows): array
    {
        $returns = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && filled($row['return_id'] ?? null)) {
                $returns[] = self::toReturn($row);
            }
        }

        return $returns;
    }

    /** @param  array<string, mixed>  $row */
    public static function toReturn(array $row): ChannelReturnData
    {
        $grouped = [];

        foreach ($row['return_line_items'] ?? [] as $line) {
            if (! is_array($line) || blank($line['sku_id'] ?? null)) {
                continue;
            }

            $skuId = (string) $line['sku_id'];
            $sku = trim((string) ($line['seller_sku'] ?? ''));

            $grouped[$skuId] ??= [
                'external_product_id' => filled($line['product_id'] ?? null) ? (string) $line['product_id'] : '',
                'external_variant_id' => $skuId,
                'external_sku' => $sku === '' ? null : mb_substr($sku, 0, 100),
                'quantity' => 0,
            ];
            $grouped[$skuId]['quantity'] += max(1, (int) ($line['quantity'] ?? 1));
        }

        $status = mb_substr((string) ($row['return_status'] ?? ''), 0, 40);
        $needsLogistics = (string) ($row['return_type'] ?? '') !== self::REFUND_ONLY;
        $refund = $row['refund_amount']['refund_total'] ?? null;
        $time = fn ($t) => is_numeric($t) && (int) $t > 0 ? CarbonImmutable::createFromTimestamp((int) $t, date_default_timezone_get()) : null;

        return new ChannelReturnData(
            returnSn: (string) $row['return_id'],
            orderSn: (string) ($row['order_id'] ?? ''),
            status: $status,
            reason: self::reason($row),
            items: array_values($grouped),
            needsLogistics: $needsLogistics,
            final: in_array($status, self::FINAL_STATUSES, true),
            goodsBack: $needsLogistics && ! in_array($status, self::DROPPED, true),
            trackingNumber: filled($row['return_tracking_number'] ?? null) ? mb_substr((string) $row['return_tracking_number'], 0, 100) : null,
            refundAmount: is_numeric($refund) ? number_format((float) $refund, 2, '.', '') : null,
            createdAt: $time($row['create_time'] ?? null),
            updatedAt: $time($row['update_time'] ?? null),
        );
    }

    /**
     * Alasan TikTok berupa teks bebas sesuai bahasa toko; dipetakan kasar.
     *
     * @param  array<string, mixed>  $row
     */
    public static function reason(array $row): string
    {
        $text = mb_strtolower(((string) ($row['return_reason'] ?? '')).' '.((string) ($row['return_reason_text'] ?? '')));
        $has = fn (string ...$words) => array_filter($words, fn ($w) => str_contains($text, $w)) !== [];

        return match (true) {
            $has('damage', 'rusak', 'cacat', 'defect') => 'damaged',
            $has('wrong size', 'size', 'ukuran') => 'wrong_size',
            $has('wrong', 'salah') => 'wrong_item',
            $has('missing', 'kurang', 'hilang') => 'missing',
            $has('describ', 'sesuai') => 'not_as_described',
            $has('mind', 'tidak jadi', 'no longer') => 'changed_mind',
            $has('deliver', 'tidak diterima') => 'failed_delivery',
            default => 'other',
        };
    }
}
