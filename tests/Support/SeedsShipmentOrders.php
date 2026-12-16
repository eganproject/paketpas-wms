<?php

namespace Tests\Support;

use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\ShipmentOrderItem;
use Illuminate\Support\Carbon;

/**
 * Membuat pesanan gudang (shipment_orders) untuk tes dari baris bergaya
 * eksport TikTok: baris pertama judul kolom, sisanya data. Dulu tes memakai
 * Import Resi untuk ini; fiturnya sudah dihapus, jadi pesanan dibuat langsung
 * seperti yang dilakukan sinkron pesanan toko.
 *
 * Baris dengan resi sama digabung jadi satu pesanan. Resi yang sudah ada
 * dilewati. Status "batal" langsung menandai pesanan dibatalkan.
 */
trait SeedsShipmentOrders
{
    /**
     * @param  array<int, array<int, string>>  $rows
     * @return array<int, ShipmentOrder>
     */
    protected function seedOrdersFromRows(array $rows, string $marketplace = 'TikTok Shop'): array
    {
        $header = array_map(fn ($title) => strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $title)), array_shift($rows));
        $products = Product::pluck('id', 'sku')->mapWithKeys(fn ($id, $sku) => [strtoupper(trim($sku)) => $id]);
        $grouped = [];

        foreach ($rows as $row) {
            $value = function (string $column) use ($header, $row): ?string {
                $index = array_search($column, $header, true);
                $text = $index === false ? null : trim((string) ($row[$index] ?? ''));

                return $text === '' ? null : $text;
            };

            $tracking = $value('trackingid');

            if ($tracking === null) {
                continue;
            }

            $grouped[$tracking] ??= [
                'order' => [
                    'tracking_number' => $tracking,
                    'order_number' => $value('orderid'),
                    'marketplace' => $marketplace,
                    'order_status' => $value('orderstatus'),
                    'courier' => $value('shippingprovidername'),
                    'shipping_method' => $value('deliveryoption'),
                    'buyer_note' => $value('buyermessage'),
                    'buyer_name' => $value('recipient') ?? $value('buyerusername'),
                    'store_name' => $value('storename') ?? $value('warehousename'),
                    'order_date' => $this->seedDate($value('createdtime')),
                    'paid_at' => $this->seedDate($value('paidtime')),
                ],
                'items' => [],
            ];

            $sku = $value('sellersku') ?? $value('variation') ?? '';
            $key = strtoupper($sku);
            $amount = $value('skusubtotalafterdiscount');
            $item = &$grouped[$tracking]['items'][$key];
            $item ??= ['sku' => $sku, 'product_name' => $value('productname'), 'quantity' => 0, 'amount' => null];
            $item['quantity'] += (int) ($value('quantity') ?? 1);
            if ($amount !== null) {
                $item['amount'] = ($item['amount'] ?? 0) + (float) str_replace([',', 'Rp', ' '], ['', '', ''], $amount);
            }
            unset($item);
        }

        $created = [];

        foreach ($grouped as $tracking => $data) {
            if (ShipmentOrder::where('tracking_number', $tracking)->exists()) {
                continue;
            }

            $order = new ShipmentOrder($data['order']);

            if (ShipmentOrder::looksCancelled($data['order']['order_status'])) {
                $order->cancelled_at = now();
            }

            $order->save();

            foreach ($data['items'] as $key => $item) {
                ShipmentOrderItem::create($item + [
                    'shipment_order_id' => $order->id,
                    'product_id' => $products[$key] ?? null,
                ]);
            }

            $created[] = $order;
        }

        return $created;
    }

    private function seedDate(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        foreach (['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            $date = \DateTime::createFromFormat('!'.$format, $value);

            if ($date !== false) {
                return Carbon::instance($date)->toDateTimeString();
            }
        }

        return Carbon::parse($value)->toDateTimeString();
    }
}
