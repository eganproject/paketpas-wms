<?php

namespace Tests\Feature\Manufacturing;

use App\Models\Inbound;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;

class PurchasingTest extends ManufacturingTestCase
{
    /** PO berisi 20 m kain @25.000 dan 10 pcs dress @80.000, langsung dipesan. */
    protected function order(): PurchaseOrder
    {
        $supplier = $this->supplier();
        $this->material();
        $this->product('DRESS-01', 60000, 10);
        $material = \App\Models\Material::firstOrFail();
        $product = \App\Models\Product::firstOrFail();

        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id,
            'date' => today()->toDateString(),
            'expected_date' => today()->addDays(3)->toDateString(),
            'place' => 1,
            'items' => [
                ['item_type' => 'material', 'material_id' => $material->id, 'quantity' => '20', 'unit_price' => 25000],
                ['item_type' => 'product', 'product_id' => $product->id, 'quantity' => 10, 'unit_price' => 80000],
            ],
        ])->assertSessionHasNoErrors();

        return PurchaseOrder::firstOrFail();
    }

    public function test_purchase_pages_render(): void
    {
        $order = $this->order();
        $this->post(route('admin.purchase-orders.receive.store', $order), [
            'date' => today()->toDateString(),
            'items' => $order->items->mapWithKeys(fn ($item) => [$item->id => $item->quantity])->all(),
        ])->assertSessionHasNoErrors();
        $this->post(route('admin.purchase-orders.bill.store', $order), [
            'date' => today()->toDateString(),
            'items' => $order->items->mapWithKeys(fn ($item) => [$item->id => $item->quantity])->all(),
        ])->assertSessionHasNoErrors();

        foreach ([
            route('admin.purchase-orders.index'),
            route('admin.purchase-orders.create'),
            route('admin.purchase-orders.show', $order),
            route('admin.purchase-bills.index'),
            route('admin.purchase-bills.show', PurchaseBill::firstOrFail()),
        ] as $page) {
            $this->get($page)->assertOk();
            // Tampilan /app memakai JSON lewat ViewDataSerializer: PO yang
            // dimuat sebagian (order:id,code) dulu membuat statusLabel() null
            // dan halaman Tagihan error 500.
            $this->getJson($page, ['X-Paketpas-Client' => 'next'])->assertOk();
        }

        $this->getJson(route('admin.purchase-bills.index'), ['X-Paketpas-Client' => 'next'])
            ->assertOk()
            ->assertJsonPath('data.bills.data.0.order.status_label', 'Diterima Penuh');
    }

    public function test_draft_order_can_be_edited_and_receive_page_needs_ordered_status(): void
    {
        $supplier = $this->supplier();
        $product = $this->product();

        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id,
            'date' => today()->toDateString(),
            'items' => [['item_type' => 'product', 'product_id' => $product->id, 'quantity' => 5, 'unit_price' => 1000]],
        ])->assertSessionHasNoErrors();

        $order = PurchaseOrder::firstOrFail();
        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $order->status);
        $this->assertSame(5000.0, $order->total);
        $this->get(route('admin.purchase-orders.edit', $order))->assertOk();
        $this->get(route('admin.purchase-orders.receive', $order))->assertRedirect();

        $this->put(route('admin.purchase-orders.update', $order), [
            'supplier_id' => $supplier->id,
            'date' => today()->toDateString(),
            'items' => [['item_type' => 'product', 'product_id' => $product->id, 'quantity' => 7, 'unit_price' => 1000]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(7000.0, $order->fresh()->total);

        $this->post(route('admin.purchase-orders.place', $order))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrder::STATUS_ORDERED, $order->fresh()->status);
        $this->get(route('admin.purchase-orders.edit', $order))->assertRedirect();
    }

    public function test_finished_goods_must_be_whole_numbers(): void
    {
        $supplier = $this->supplier();
        $product = $this->product();

        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id,
            'date' => today()->toDateString(),
            'items' => [['item_type' => 'product', 'product_id' => $product->id, 'quantity' => 1.5, 'unit_price' => 1000]],
        ])->assertSessionHasErrors('items.0.quantity');
    }

    public function test_partial_receipt_updates_stock_cost_and_status(): void
    {
        $order = $this->order();
        [$fabric, $dress] = [$order->items->firstWhere('item_type', 'material'), $order->items->firstWhere('item_type', 'product')];

        $this->post(route('admin.purchase-orders.receive.store', $order), [
            'date' => today()->toDateString(),
            'delivery_note' => 'SJ-001',
            'items' => [$fabric->id => '12.5', $dress->id => 4],
        ])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(PurchaseOrder::STATUS_PARTIAL, $order->status);

        $material = \App\Models\Material::firstOrFail();
        $this->assertSame(12.5, $material->stock);
        $this->assertEqualsWithDelta(25000, $material->cost, 0.01);

        // Barang jadi masuk lewat Barang Masuk yang diposting otomatis.
        $inbound = Inbound::with('items')->firstOrFail();
        $this->assertSame(Inbound::STATUS_POSTED, $inbound->status);
        $this->assertSame($order->code, $inbound->reference);
        $this->assertNotNull($inbound->purchase_receipt_id);
        // Dicatat eceran: tidak ada koli/QR yang dibuat.
        $this->assertSame(0, $inbound->items->first()->carton_quantity);
        $this->assertSame((int) $inbound->items->first()->quantity, $inbound->items->first()->loose_quantity);
        $this->assertSame(0, \App\Models\Carton::count());
        $product = \App\Models\Product::firstOrFail();
        $this->assertSame(14, $product->stock);
        // (10 x 60.000 + 4 x 80.000) / 14
        $this->assertEqualsWithDelta(65714.29, (float) $product->cost, 0.01);

        // Tidak boleh menerima lebih dari sisa.
        $this->post(route('admin.purchase-orders.receive.store', $order), [
            'date' => today()->toDateString(),
            'items' => [$fabric->id => 8],
        ])->assertSessionHasErrors('items');

        $this->post(route('admin.purchase-orders.receive.store', $order), [
            'date' => today()->toDateString(),
            'items' => [$fabric->id => 7.5, $dress->id => 6],
        ])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $order->fresh()->status);

        // Persediaan di jurnal = nilai penerimaan; belum ditagih.
        $this->assertSame(500000.0, $this->balance('inventory_materials'));
        $this->assertSame(1300000.0, $this->balance('grni'));
        $this->assertJournalsBalanced();
    }

    public function test_bill_payment_and_cancellation_flow(): void
    {
        $order = $this->order();
        $all = $order->items->mapWithKeys(fn ($item) => [$item->id => $item->quantity])->all();

        $this->post(route('admin.purchase-orders.receive.store', $order), ['date' => today()->toDateString(), 'items' => $all])
            ->assertSessionHasNoErrors();

        $this->post(route('admin.purchase-orders.bill.store', $order), [
            'invoice_number' => 'INV/2026/001',
            'date' => today()->toDateString(),
            'due_date' => today()->addDays(30)->toDateString(),
            'shipping_cost' => 50000,
            'tax' => 143000,
            'discount' => 13000,
            'items' => $all,
        ])->assertSessionHasNoErrors();

        $bill = PurchaseBill::firstOrFail();
        $this->assertSame(1300000.0, $bill->subtotal);
        $this->assertSame(1480000.0, $bill->total);
        $this->assertSame(PurchaseBill::STATUS_UNPAID, $bill->status);
        $this->assertSame(0.0, $this->balance('grni'));
        $this->assertSame(1480000.0, $this->balance('accounts_payable'));

        // Barang yang sudah ditagih tidak bisa ditagih lagi.
        $this->get(route('admin.purchase-orders.bill', $order))->assertRedirect();
        $this->post(route('admin.purchase-orders.bill.store', $order), ['date' => today()->toDateString(), 'items' => $all])
            ->assertSessionHasErrors('items');

        $this->post(route('admin.purchase-bills.pay', $bill), ['date' => today()->toDateString(), 'amount' => 2000000, 'method' => 'transfer'])
            ->assertSessionHasErrors('amount');
        $this->post(route('admin.purchase-bills.pay', $bill), ['date' => today()->toDateString(), 'amount' => 480000, 'method' => 'transfer'])
            ->assertSessionHasNoErrors();
        $this->assertSame(PurchaseBill::STATUS_PARTIAL, $bill->fresh()->status);

        $this->post(route('admin.purchase-bills.cancel', $bill))->assertSessionHasErrors('status');

        $this->post(route('admin.purchase-bills.pay', $bill), ['date' => today()->toDateString(), 'amount' => 1000000, 'method' => 'cash'])
            ->assertSessionHasNoErrors();
        $bill->refresh();
        $this->assertSame(PurchaseBill::STATUS_PAID, $bill->status);
        $this->assertSame(0.0, $this->balance('accounts_payable'));
        $this->assertSame(-1480000.0, $this->balance('cash'));

        $payment = $bill->payments()->reorder('id', 'desc')->first();
        $this->post(route('admin.purchase-bills.payments.void', [$bill, $payment]))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseBill::STATUS_PARTIAL, $bill->fresh()->status);
        $this->assertSame(1000000.0, $this->balance('accounts_payable'));

        // Batalkan semua pembayaran lalu tagihan: barang bisa ditagih ulang.
        $this->post(route('admin.purchase-bills.payments.void', [$bill, $bill->payments()->first()]))->assertSessionHasNoErrors();
        $this->post(route('admin.purchase-bills.cancel', $bill))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseBill::STATUS_CANCELLED, $bill->fresh()->status);
        $this->assertSame(0.0, PurchaseOrderItem::sum('billed_quantity') * 1.0);
        $this->assertSame(1300000.0, $this->balance('grni'));
        $this->assertJournalsBalanced();
    }

    public function test_order_with_receipts_cannot_be_cancelled_but_can_be_closed(): void
    {
        $order = $this->order();
        $fabric = $order->items->firstWhere('item_type', 'material');

        $this->post(route('admin.purchase-orders.receive.store', $order), ['date' => today()->toDateString(), 'items' => [$fabric->id => 5]]);

        $this->post(route('admin.purchase-orders.cancel', $order))->assertSessionHasErrors('status');
        $this->post(route('admin.purchase-orders.close', $order))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrder::STATUS_CLOSED, $order->fresh()->status);
        $this->get(route('admin.purchase-orders.receive', $order))->assertRedirect();
    }

    public function test_material_lines_are_refused_when_materials_module_is_off(): void
    {
        \App\Models\Tenant::whereKey(1)->update(['module_overrides' => json_encode(['attendance' => true, 'materials' => false])]);
        $supplier = $this->supplier();
        $material = $this->material();

        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id,
            'date' => today()->toDateString(),
            'items' => [['item_type' => 'material', 'material_id' => $material->id, 'quantity' => 1, 'unit_price' => 1]],
        ])->assertSessionHasErrors('items.0.item_type');

        $this->get(route('admin.materials.index'))->assertForbidden();
        $this->get(route('admin.production-orders.index'))->assertForbidden();
    }
}
