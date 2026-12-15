<?php

namespace App\Channels\Shopee;

use App\Channels\Data\ChannelReturnData;
use App\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Retur Shopee (/returns/get_return_list, /returns/get_return_detail),
 * diporting dari Optima. Hanya menerjemahkan; dokumen retur gudang
 * disiapkan App\Channels\ChannelReturnLinker.
 *
 * Alasan Shopee dipetakan ke alasan Paketpas: failed_delivery, wrong_item,
 * damaged, not_as_described, changed_mind, missing, wrong_size, other.
 */
class ShopeeReturns
{
    public const FINAL_STATUSES = ['CANCELLED', 'CLOSED', 'ACCEPTED', 'REFUND_PAID'];

    public const REASONS = [
        'NOT_RECEIPT' => 'failed_delivery',
        'WRONG_ITEM' => 'wrong_item',
        'ITEM_WRONGDAMAGED' => 'damaged',
        'ITEM_DAMAGED' => 'damaged',
        'DAMAGED_PACKAGE' => 'damaged',
        'FUNCTIONAL_DMG' => 'damaged',
        'DIFFERENT_DESCRIPTION' => 'not_as_described',
        'DESCRIPTION_NOT_MATCH' => 'not_as_described',
        'MUTUAL_AGREE' => 'changed_mind',
        'CHANGE_MIND' => 'changed_mind',
        'ITEM_MISSING' => 'missing',
        'WRONG_SIZE' => 'wrong_size',
    ];

    public const PAGE_SIZE = 50;

    public function __construct(private readonly ShopeeDriver $driver) {}

    /**
     * Satu halaman retur yang diajukan dalam rentang waktu (maks 15 hari,
     * batas Shopee). get_return_list memfilter waktu pengajuan saja, jadi
     * perubahan retur lama diambil lewat detail().
     *
     * @return array{returns: list<ChannelReturnData>, more: bool}
     */
    public function page(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, int $pageNo = 0): array
    {
        $to = $to->getTimestamp() - $from->getTimestamp() > 15 * 86400 ? $from->copy()->addDays(15) : $to;

        $response = $this->driver->get($account, '/api/v2/returns/get_return_list', [
            'page_no' => $pageNo,
            'page_size' => self::PAGE_SIZE,
            'create_time_from' => $from->getTimestamp(),
            'create_time_to' => $to->getTimestamp(),
        ])['response'] ?? [];

        $returns = [];

        foreach ($response['return'] ?? [] as $row) {
            if (is_array($row) && filled($row['return_sn'] ?? null)) {
                $returns[] = self::toReturn($row);
            }
        }

        return ['returns' => $returns, 'more' => ! empty($response['more'])];
    }

    public function detail(ChannelAccount $account, string $returnSn): ?ChannelReturnData
    {
        $row = $this->driver->get($account, '/api/v2/returns/get_return_detail', ['return_sn' => $returnSn])['response'] ?? [];

        return is_array($row) && filled($row['return_sn'] ?? null) ? self::toReturn($row) : null;
    }

    /** @param  array<string, mixed>  $row */
    public static function toReturn(array $row): ChannelReturnData
    {
        $items = [];

        foreach ($row['item'] ?? [] as $line) {
            if (! is_array($line) || ! isset($line['item_id'])) {
                continue;
            }

            $sku = trim((string) (($line['variation_sku'] ?? '') !== '' ? $line['variation_sku'] : ($line['item_sku'] ?? '')));
            $items[] = [
                'external_product_id' => (string) $line['item_id'],
                'external_variant_id' => ShopeeOrderMapper::variantId($line['model_id'] ?? 0),
                'external_sku' => $sku === '' ? null : mb_substr($sku, 0, 100),
                'quantity' => max(0, (int) ($line['amount'] ?? 0)),
            ];
        }

        $status = mb_substr((string) ($row['status'] ?? ''), 0, 40);
        $needsLogistics = ($row['needs_logistics'] ?? true) !== false;
        $time = fn ($t) => is_numeric($t) && (int) $t > 0 ? CarbonImmutable::createFromTimestamp((int) $t, date_default_timezone_get()) : null;

        return new ChannelReturnData(
            returnSn: (string) $row['return_sn'],
            orderSn: (string) ($row['order_sn'] ?? ''),
            status: $status,
            reason: self::REASONS[(string) ($row['reason'] ?? '')] ?? 'other',
            items: $items,
            needsLogistics: $needsLogistics,
            final: in_array($status, self::FINAL_STATUSES, true),
            goodsBack: $needsLogistics && ! in_array($status, ['CANCELLED', 'CLOSED'], true),
            trackingNumber: filled($row['tracking_number'] ?? null) ? mb_substr((string) $row['tracking_number'], 0, 100) : null,
            refundAmount: is_numeric($row['refund_amount'] ?? null) ? number_format((float) $row['refund_amount'], 2, '.', '') : null,
            createdAt: $time($row['create_time'] ?? null),
            updatedAt: $time($row['update_time'] ?? null),
        );
    }
}
