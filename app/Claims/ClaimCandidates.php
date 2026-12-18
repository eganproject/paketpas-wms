<?php

namespace App\Claims;

use App\Models\ChannelOrder;
use App\Models\ChannelReturn;
use App\Models\MarketplaceClaim;
use App\Models\ReturnReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Kejadian yang kemungkinan perlu diklaim ("Perlu Diklaim"), dihitung dari
 * data yang sudah ada tanpa memanggil marketplace:
 *
 *  - return_overdue   retur marketplace yang barangnya harus kembali, tetapi
 *                     dokumen retur gudangnya belum diposting setelah
 *                     claims.return_overdue_days hari.
 *  - transit_overdue  pesanan masih berstatus "dikirim" (belum sampai)
 *                     setelah claims.transit_overdue_days hari sejak dikirim.
 *  - return_problem   retur marketplace yang sudah diterima tetapi ada barang
 *                     rusak atau barang bukan milik kita (60 hari terakhir).
 *
 * Kejadian yang sudah punya klaim (status apa pun) tidak muncul lagi.
 */
class ClaimCandidates
{
    public const KINDS = [
        'return_overdue' => 'Retur belum kembali',
        'transit_overdue' => 'Paket tertahan di kurir',
        'return_problem' => 'Retur kembali rusak / tidak sesuai',
    ];

    /** Retur bermasalah yang sudah diterima hanya dicari sejauh ini ke belakang. */
    public const PROBLEM_LOOKBACK_DAYS = 60;

    public function returnOverdueQuery(): Builder
    {
        $cutoff = now()->subDays(max(1, (int) module_setting('claims.return_overdue_days')));

        return ChannelReturn::query()
            ->where('needs_goods_back', true)
            ->whereIn('link_status', [ChannelReturn::LINK_WAITING, ChannelReturn::LINK_NEEDS_MAPPING, ChannelReturn::LINK_LINKED])
            ->where('external_created_at', '<=', $cutoff)
            ->where(fn (Builder $q) => $q->whereNull('return_receipt_id')
                ->orWhereNotExists(fn ($sub) => $sub->from('return_receipts')
                    ->whereColumn('return_receipts.id', 'channel_returns.return_receipt_id')
                    ->where('return_receipts.status', ReturnReceipt::STATUS_POSTED)))
            ->whereNotExists(fn ($sub) => $sub->from('marketplace_claims')
                ->whereColumn('marketplace_claims.channel_return_id', 'channel_returns.id'));
    }

    public function transitOverdueQuery(): Builder
    {
        $cutoff = now()->subDays(max(1, (int) module_setting('claims.transit_overdue_days')))->format('Y-m-d H:i:s');

        return ChannelOrder::query()
            ->where('channel_orders.status', ChannelOrder::STATUS_SHIPPED)
            ->leftJoin('shipment_orders', 'shipment_orders.id', '=', 'channel_orders.shipment_order_id')
            ->whereRaw('COALESCE(shipment_orders.shipped_at, channel_orders.external_updated_at, channel_orders.ordered_at) <= ?', [$cutoff])
            ->whereNotExists(fn ($sub) => $sub->from('marketplace_claims')
                ->whereColumn('marketplace_claims.channel_order_id', 'channel_orders.id'))
            ->select('channel_orders.*')
            ->selectRaw('COALESCE(shipment_orders.shipped_at, channel_orders.external_updated_at, channel_orders.ordered_at) as sent_at');
    }

    public function returnProblemQuery(): Builder
    {
        return ReturnReceipt::query()
            ->where('type', ReturnReceipt::TYPE_MARKETPLACE)
            ->where('status', ReturnReceipt::STATUS_POSTED)
            ->where('date', '>=', now()->subDays(self::PROBLEM_LOOKBACK_DAYS)->toDateString())
            ->where(fn (Builder $q) => $q
                ->whereHas('items', fn (Builder $i) => $i->where('damaged_quantity', '>', 0))
                ->orWhereHas('foreignItems'))
            ->whereNotExists(fn ($sub) => $sub->from('marketplace_claims')
                ->whereColumn('marketplace_claims.return_receipt_id', 'return_receipts.id'));
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return [
            'return_overdue' => $this->returnOverdueQuery()->count(),
            'transit_overdue' => $this->transitOverdueQuery()->count(),
            'return_problem' => $this->returnProblemQuery()->count(),
        ];
    }

    /**
     * Daftar kejadian untuk tampilan, yang paling lama di atas.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function list(?string $kind = null, ?int $accountId = null, int $limit = 200): Collection
    {
        $rows = collect();

        if ($kind === null || $kind === 'return_overdue') {
            $returns = $this->returnOverdueQuery()
                ->when($accountId, fn ($q) => $q->where('channel_account_id', $accountId))
                ->with(['account:id,name,channel', 'returnReceipt:id,code,status'])
                ->orderBy('external_created_at')->limit($limit)->get();
            $orders = $this->ordersFor($returns);

            foreach ($returns as $return) {
                $order = $orders[$return->channel_account_id.'|'.$return->external_order_id] ?? null;
                $rows->push($this->row('return_overdue', $return->id, $return->external_created_at, [
                    'account' => $return->account,
                    'external_order_id' => $return->external_order_id,
                    'tracking_number' => $return->tracking_number,
                    'courier' => $order?->courier,
                    'detail' => trim(($return->frontendAttributes()['reason_label'] ?? '').' · '.$return->frontendAttributes()['link_label'], ' ·'),
                    'document' => $return->returnReceipt ? ['code' => $return->returnReceipt->code, 'status' => $return->returnReceipt->status] : null,
                    'estimated_value' => $return->refund_amount !== null ? (float) $return->refund_amount : $this->orderValue($order),
                ]));
            }
        }

        if ($kind === null || $kind === 'transit_overdue') {
            $orders = $this->transitOverdueQuery()
                ->when($accountId, fn ($q) => $q->where('channel_orders.channel_account_id', $accountId))
                ->with('account:id,name,channel')
                ->orderBy('sent_at')->limit($limit)->get();

            foreach ($orders as $order) {
                $rows->push($this->row('transit_overdue', $order->id, $order->sent_at ? CarbonImmutable::parse($order->sent_at) : null, [
                    'account' => $order->account,
                    'external_order_id' => $order->external_order_id,
                    'tracking_number' => $order->tracking_number,
                    'courier' => $order->courier,
                    'detail' => 'Masih "dikirim", belum sampai ke pembeli',
                    'document' => null,
                    'estimated_value' => $order->total_amount !== null ? (float) $order->total_amount : null,
                ]));
            }
        }

        if (($kind === null || $kind === 'return_problem') && $accountId === null) {
            $receipts = $this->returnProblemQuery()
                ->withSum('items as damaged_total', 'damaged_quantity')
                ->withCount('foreignItems')
                ->orderBy('date')->limit($limit)->get();

            foreach ($receipts as $receipt) {
                $parts = array_filter([
                    $receipt->damaged_total > 0 ? "{$receipt->damaged_total} barang rusak" : null,
                    $receipt->foreign_items_count > 0 ? "{$receipt->foreign_items_count} barang bukan milik kita" : null,
                ]);
                $rows->push($this->row('return_problem', $receipt->id, $receipt->date ? CarbonImmutable::parse($receipt->date) : null, [
                    'account' => null,
                    'marketplace' => $receipt->marketplace,
                    'external_order_id' => $receipt->reference,
                    'tracking_number' => $receipt->tracking_number,
                    'courier' => null,
                    'detail' => implode(', ', $parts),
                    'document' => ['code' => $receipt->code, 'status' => $receipt->status, 'id' => $receipt->id],
                    'estimated_value' => null,
                ]));
            }
        }

        return $rows->sortBy('since')->values();
    }

    /**
     * Isian awal klaim dari satu kejadian.
     *
     * @return array{draft: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function prefill(string $kind, int $id): array
    {
        $deadlineDays = max(1, (int) module_setting('claims.deadline_days'));

        return match ($kind) {
            'return_overdue' => $this->prefillReturn(ChannelReturn::query()->findOrFail($id), $deadlineDays),
            'transit_overdue' => $this->prefillTransit(ChannelOrder::query()->with('items')->findOrFail($id), $deadlineDays),
            'return_problem' => $this->prefillProblem(ReturnReceipt::query()->with(['items.product', 'foreignItems'])->findOrFail($id), $deadlineDays),
            default => abort(404),
        };
    }

    private function prefillReturn(ChannelReturn $return, int $deadlineDays): array
    {
        $order = ChannelOrder::query()->with('items')
            ->where('channel_account_id', $return->channel_account_id)
            ->where('external_order_id', $return->external_order_id)
            ->first();
        $items = [];

        foreach ($return->items ?? [] as $line) {
            $match = $order?->items->first(fn ($i) => ($line['external_variant_id'] ?? '') !== '' && $i->external_variant_id === ($line['external_variant_id'] ?? null))
                ?? $order?->items->first(fn ($i) => filled($line['external_sku'] ?? null) && $i->external_sku === $line['external_sku'])
                ?? $order?->items->first(fn ($i) => ($line['external_product_id'] ?? '') !== '' && $i->external_product_id === $line['external_product_id']);
            $items[] = [
                'product_id' => $match?->product_id,
                'description' => $match?->name ?? ($line['external_sku'] ?? null),
                'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
                'unit_value' => $match?->unit_price !== null ? (float) $match->unit_price : 0,
            ];
        }

        $since = $return->external_created_at ?? now();

        return [
            'draft' => [
                'type' => MarketplaceClaim::TYPE_RETURN_NOT_RECEIVED,
                'party' => 'marketplace',
                'channel_account_id' => $return->channel_account_id,
                'channel_order_id' => $order?->id,
                'channel_return_id' => $return->id,
                'return_receipt_id' => $return->return_receipt_id,
                'shipment_order_id' => $order?->shipment_order_id,
                'external_order_id' => $return->external_order_id,
                'tracking_number' => $return->tracking_number,
                'courier' => $order?->courier,
                'incident_date' => $since->toDateString(),
                'deadline_date' => today()->addDays($deadlineDays)->toDateString(),
                'description' => 'Retur '.$return->external_return_id.' sudah '.(int) $since->diffInDays(now()).' hari belum diterima gudang.',
                'claimed_amount' => $return->refund_amount !== null ? (float) $return->refund_amount : $this->sum($items),
            ],
            'items' => $items,
        ];
    }

    private function prefillTransit(ChannelOrder $order, int $deadlineDays): array
    {
        $sent = $order->shipmentOrder?->shipped_at ?? $order->external_updated_at ?? $order->ordered_at ?? now();
        $items = $order->items->map(fn ($i) => [
            'product_id' => $i->product_id,
            'description' => $i->name,
            'quantity' => (int) $i->quantity,
            'unit_value' => (float) ($i->unit_price ?? 0),
        ])->all();

        return [
            'draft' => [
                'type' => MarketplaceClaim::TYPE_LOST,
                'party' => 'marketplace',
                'channel_account_id' => $order->channel_account_id,
                'channel_order_id' => $order->id,
                'shipment_order_id' => $order->shipment_order_id,
                'external_order_id' => $order->external_order_id,
                'tracking_number' => $order->tracking_number,
                'courier' => $order->courier,
                'incident_date' => $sent->toDateString(),
                'deadline_date' => today()->addDays($deadlineDays)->toDateString(),
                'description' => 'Paket dikirim '.$sent->format('d/m/Y').', sudah '.(int) $sent->diffInDays(now()).' hari belum sampai ke pembeli.',
                'claimed_amount' => $order->total_amount !== null ? (float) $order->total_amount : $this->sum($items),
            ],
            'items' => $items,
        ];
    }

    private function prefillProblem(ReturnReceipt $receipt, int $deadlineDays): array
    {
        $order = $receipt->shipment_order_id
            ? ChannelOrder::query()->with('items')->where('shipment_order_id', $receipt->shipment_order_id)->first()
            : null;
        $items = [];

        foreach ($receipt->items->where('damaged_quantity', '>', 0) as $line) {
            $price = $order?->items->firstWhere('product_id', $line->product_id)?->unit_price;
            $items[] = [
                'product_id' => $line->product_id,
                'description' => $line->product?->name.' (rusak)',
                'quantity' => (int) $line->damaged_quantity,
                'unit_value' => $price !== null ? (float) $price : 0,
            ];
        }

        foreach ($receipt->foreignItems as $foreign) {
            $items[] = [
                'product_id' => null,
                'description' => 'Barang bukan milik kita: '.$foreign->description,
                'quantity' => (int) $foreign->quantity,
                'unit_value' => 0,
            ];
        }

        // Barang milik kita yang tertukar barang asing tidak kembali: nilainya
        // ikut diklaim bila jumlah yang kembali lebih sedikit dari pesanan.
        if ($order && $receipt->foreignItems->isNotEmpty()) {
            foreach ($order->items as $orderItem) {
                $back = (int) $receipt->items->where('product_id', $orderItem->product_id)->sum('quantity');
                $missing = (int) $orderItem->quantity - $back;
                if ($missing > 0) {
                    $items[] = [
                        'product_id' => $orderItem->product_id,
                        'description' => $orderItem->name.' (tidak kembali)',
                        'quantity' => $missing,
                        'unit_value' => (float) ($orderItem->unit_price ?? 0),
                    ];
                }
            }
        }

        $date = $receipt->date ? CarbonImmutable::parse($receipt->date) : CarbonImmutable::today();

        return [
            'draft' => [
                'type' => MarketplaceClaim::TYPE_RETURN_DAMAGED,
                'party' => 'marketplace',
                'channel_account_id' => $order?->channel_account_id,
                'channel_order_id' => $order?->id,
                'channel_return_id' => $order ? ChannelReturn::query()->where('return_receipt_id', $receipt->id)->value('id') : null,
                'return_receipt_id' => $receipt->id,
                'shipment_order_id' => $receipt->shipment_order_id,
                'external_order_id' => $order?->external_order_id ?? $receipt->reference,
                'tracking_number' => $receipt->tracking_number,
                'courier' => $order?->courier,
                'incident_date' => $date->toDateString(),
                'deadline_date' => today()->addDays($deadlineDays)->toDateString(),
                'description' => 'Retur '.$receipt->code.' diterima tidak sesuai.',
                'claimed_amount' => $this->sum($items),
            ],
            'items' => $items,
        ];
    }

    /** @param  list<array<string, mixed>>  $items */
    private function sum(array $items): float
    {
        return round(array_sum(array_map(fn ($i) => (float) $i['unit_value'] * (int) $i['quantity'], $items)), 2);
    }

    /** @return array<string, ChannelOrder> */
    private function ordersFor(Collection $returns): array
    {
        if ($returns->isEmpty()) {
            return [];
        }

        return ChannelOrder::query()
            ->whereIn('external_order_id', $returns->pluck('external_order_id')->unique()->all())
            ->get(['id', 'channel_account_id', 'external_order_id', 'courier', 'total_amount'])
            ->keyBy(fn ($o) => $o->channel_account_id.'|'.$o->external_order_id)
            ->all();
    }

    private function orderValue(?ChannelOrder $order): ?float
    {
        return $order?->total_amount !== null ? (float) $order->total_amount : null;
    }

    /** @param  array<string, mixed>  $data */
    private function row(string $kind, int $id, ?\DateTimeInterface $since, array $data): array
    {
        return [
            'key' => $kind.':'.$id,
            'kind' => $kind,
            'kind_label' => self::KINDS[$kind],
            'id' => $id,
            'since' => $since?->format(DATE_ATOM),
            'days' => $since ? (int) CarbonImmutable::parse($since)->diffInDays(now()) : null,
        ] + $data;
    }
}
