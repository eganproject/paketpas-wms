<?php

namespace App\Purchasing;

use App\Events\InventoryDocumentPosted;
use App\Inventory\MaterialStock;
use App\Inventory\ProductCost;
use App\Models\Inbound;
use App\Models\Material;
use App\Models\Product;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bisnis modul Pembelian. Controller hanya memvalidasi bentuk input;
 * semua perubahan status, stok, dan utang lewat sini.
 */
class Purchasing
{
    public function __construct(
        protected MaterialStock $materials,
        protected StockService $stock,
        protected ProductCost $productCost,
    ) {}

    /**
     * Simpan PO draft beserta barisnya (baris lama diganti).
     *
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function saveDraft(?PurchaseOrder $order, array $header, array $lines): PurchaseOrder
    {
        if ($order && ! $order->isDraft()) {
            throw ValidationException::withMessages(['status' => 'PO yang sudah dipesan tidak bisa diubah.']);
        }

        return DB::transaction(function () use ($order, $header, $lines) {
            $order ??= new PurchaseOrder(['code' => PurchaseOrder::nextCode(), 'user_id' => auth()->id()]);
            $order->fill($header);
            $order->status ??= PurchaseOrder::STATUS_DRAFT;
            $order->save();

            $order->items()->delete();

            $materials = Material::query()->whereIn('id', collect($lines)->pluck('material_id')->filter())->get()->keyBy('id');
            $products = Product::query()->whereIn('id', collect($lines)->pluck('product_id')->filter())->get()->keyBy('id');

            foreach ($lines as $line) {
                $isMaterial = $line['item_type'] === PurchaseOrderItem::TYPE_MATERIAL;
                $item = $isMaterial ? $materials->get($line['material_id']) : $products->get($line['product_id']);

                if (! $isMaterial && $item?->isBundle()) {
                    throw ValidationException::withMessages(['items' => "{$item->sku} adalah paket bundling; beli barang isinya."]);
                }

                $order->items()->create([
                    'item_type' => $line['item_type'],
                    'material_id' => $isMaterial ? $item->id : null,
                    'product_id' => $isMaterial ? null : $item->id,
                    'unit' => $item->unit ?: 'pcs',
                    'quantity' => MaterialStock::round((float) $line['quantity']),
                    'unit_price' => round((float) $line['unit_price'], 2),
                    'note' => $line['note'] ?? null,
                ]);
            }

            $order->recalculateTotal();

            return $order;
        });
    }

    public function place(PurchaseOrder $order): void
    {
        if (! $order->isDraft()) {
            throw ValidationException::withMessages(['status' => 'Hanya PO draft yang bisa dipesan.']);
        }

        if (! $order->items()->exists()) {
            throw ValidationException::withMessages(['items' => 'PO belum punya baris barang.']);
        }

        $order->forceFill(['status' => PurchaseOrder::STATUS_ORDERED, 'ordered_at' => now()])->save();
    }

    public function cancel(PurchaseOrder $order): void
    {
        if (! in_array($order->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_ORDERED], true)
            || $order->receipts()->exists()) {
            throw ValidationException::withMessages(['status' => 'PO yang sudah ada penerimaannya tidak bisa dibatalkan. Tutup saja PO-nya.']);
        }

        $order->forceFill(['status' => PurchaseOrder::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
    }

    /** Tutup PO yang sisanya tidak akan dikirim pemasok. */
    public function close(PurchaseOrder $order): void
    {
        if ($order->status !== PurchaseOrder::STATUS_PARTIAL) {
            throw ValidationException::withMessages(['status' => 'Hanya PO yang diterima sebagian yang bisa ditutup.']);
        }

        $order->forceFill(['status' => PurchaseOrder::STATUS_CLOSED, 'closed_at' => now()])->save();
    }

    /**
     * Catat penerimaan. $quantities: purchase_order_item_id => jumlah diterima.
     *
     * @param  array<int, float>  $quantities
     */
    public function receive(PurchaseOrder $order, string $date, ?string $deliveryNote, ?string $note, array $quantities, ?int $warehouseId = null): PurchaseReceipt
    {
        $receipt = DB::transaction(function () use ($order, $date, $deliveryNote, $note, $quantities, $warehouseId) {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! $order->canReceive()) {
                throw ValidationException::withMessages(['status' => 'PO ini tidak sedang menunggu barang.']);
            }

            $items = $order->items()->with(['material', 'product'])->get()->keyBy('id');
            $lines = collect($quantities)
                ->map(fn ($quantity) => MaterialStock::round((float) $quantity))
                ->filter(fn ($quantity) => $quantity > 0);

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Isi jumlah yang diterima minimal untuk satu baris.']);
            }

            $errors = [];
            foreach ($lines as $itemId => $quantity) {
                $item = $items->get($itemId);

                if (! $item) {
                    $errors[] = 'Baris PO tidak dikenal.';

                    continue;
                }

                if ($quantity - $item->remainingQuantity() > MaterialStock::EPSILON) {
                    $errors[] = sprintf('%s: diterima %s melebihi sisa PO %s.', $item->itemName(), MaterialStock::format($quantity), MaterialStock::format($item->remainingQuantity()));
                }

                if (! $item->isMaterial() && floor($quantity) != $quantity) {
                    $errors[] = "{$item->itemName()}: barang jadi harus bilangan bulat.";
                }
            }

            if ($errors) {
                throw ValidationException::withMessages(['items' => $errors]);
            }

            $receipt = PurchaseReceipt::create([
                'code' => PurchaseReceipt::nextCode(),
                'purchase_order_id' => $order->id,
                // Bawaan: gudang tujuan PO; boleh diterima di gudang lain.
                'warehouse_id' => $warehouseId ?? $order->warehouseId(),
                'date' => $date,
                'delivery_note' => $deliveryNote,
                'note' => $note,
                'user_id' => auth()->id(),
            ]);

            $productLines = [];

            foreach ($lines as $itemId => $quantity) {
                $item = $items->get($itemId);

                $receipt->items()->create([
                    'purchase_order_item_id' => $item->id,
                    'quantity' => $quantity,
                    'unit_price' => $item->unit_price,
                ]);

                $item->forceFill(['received_quantity' => MaterialStock::round($item->received_quantity + $quantity)])->save();

                if ($item->isMaterial()) {
                    $this->materials->in($item->material_id, $quantity, $item->unit_price, $receipt, "Penerimaan {$receipt->code} dari {$order->code}", $date);
                } else {
                    $productLines[] = [$item, (int) $quantity];
                }
            }

            if ($productLines) {
                $this->receiveProducts($order, $receipt, $productLines, $date);
            }

            $receipt->forceFill(['total' => round($receipt->items()->get()->sum(fn ($line) => $line->quantity * $line->unit_price), 2)])->save();
            $order->refreshReceiptStatus();

            return $receipt;
        });

        event(new InventoryDocumentPosted($receipt));

        return $receipt;
    }

    /**
     * Barang jadi masuk lewat Barang Masuk biasa, langsung diposting: pencatat
     * penerimaan PO sudah memegang izin purchase-orders.receive.
     *
     * @param  list<array{0: PurchaseOrderItem, 1: int}>  $lines
     */
    protected function receiveProducts(PurchaseOrder $order, PurchaseReceipt $receipt, array $lines, string $date): void
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(),
            'date' => $date,
            'supplier_id' => $order->supplier_id,
            'warehouse_id' => $receipt->warehouseId(),
            'reference' => $order->code,
            'note' => "Otomatis dari penerimaan {$receipt->code}",
            'status' => Inbound::STATUS_DRAFT,
            'user_id' => auth()->id(),
        ]);
        $inbound->forceFill(['purchase_receipt_id' => $receipt->id])->save();

        $before = [];
        foreach ($lines as [$item, $quantity]) {
            $inbound->items()->create([
                'product_id' => $item->product_id,
                'quantity' => $quantity,
                'damaged_quantity' => 0,
                // Penerimaan PO dicatat eceran (tanpa QR koli). Penerimaan
                // per koli tetap lewat Barang Masuk biasa.
                'carton_quantity' => 0,
                'units_per_carton' => $item->product->units_per_carton,
                'loose_quantity' => $quantity,
                // Harga pokok batch (modul Batch & Kedaluwarsa); kode batch =
                // nomor penerimaan, kedaluwarsa bisa dilengkapi di menu Batch.
                'lot_code' => $receipt->code,
                'unit_cost' => $item->unit_price,
            ]);
            $before[$item->product_id] ??= (int) $item->product->stock;
        }

        $this->stock->postInbound($inbound->fresh());

        foreach ($lines as [$item, $quantity]) {
            $product = Product::query()->findOrFail($item->product_id);
            // Baris yang sama di satu PO dihitung berurutan.
            $this->productCost->receive($product, $before[$item->product_id], $quantity, $item->unit_price);
            $before[$item->product_id] += $quantity;
        }
    }

    /**
     * Buat tagihan dari barang PO yang sudah diterima dan belum ditagih.
     *
     * @param  array<string, mixed>  $header
     * @param  array<int, float>  $quantities  purchase_order_item_id => jumlah ditagih
     */
    public function bill(PurchaseOrder $order, array $header, array $quantities): PurchaseBill
    {
        $bill = DB::transaction(function () use ($order, $header, $quantities) {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
            $items = $order->items()->with(['material', 'product'])->get()->keyBy('id');
            $lines = collect($quantities)
                ->map(fn ($quantity) => MaterialStock::round((float) $quantity))
                ->filter(fn ($quantity) => $quantity > 0);

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Isi jumlah yang ditagih minimal untuk satu baris.']);
            }

            $errors = [];
            foreach ($lines as $itemId => $quantity) {
                $item = $items->get($itemId);

                if (! $item || $quantity - $item->unbilledQuantity() > MaterialStock::EPSILON) {
                    $errors[] = sprintf('%s: hanya %s yang sudah diterima dan belum ditagih.', $item?->itemName() ?? 'Baris', MaterialStock::format($item?->unbilledQuantity() ?? 0));
                }
            }

            if ($errors) {
                throw ValidationException::withMessages(['items' => $errors]);
            }

            $bill = PurchaseBill::create($header + [
                'code' => PurchaseBill::nextCode(),
                'supplier_id' => $order->supplier_id,
                'purchase_order_id' => $order->id,
                'user_id' => auth()->id(),
            ]);

            foreach ($lines as $itemId => $quantity) {
                $item = $items->get($itemId);

                $bill->items()->create([
                    'purchase_order_item_id' => $item->id,
                    'description' => $item->itemName() ?? 'Barang',
                    'quantity' => $quantity,
                    'unit_price' => $item->unit_price,
                    'amount' => round($quantity * $item->unit_price, 2),
                ]);

                $item->forceFill(['billed_quantity' => MaterialStock::round($item->billed_quantity + $quantity)])->save();
            }

            $bill->recalculate();

            if ($bill->total < 0) {
                throw ValidationException::withMessages(['discount' => 'Diskon melebihi nilai tagihan.']);
            }

            $bill->refreshPaymentStatus();

            return $bill;
        });

        event(new InventoryDocumentPosted($bill));

        return $bill;
    }

    public function cancelBill(PurchaseBill $bill): void
    {
        DB::transaction(function () use ($bill) {
            $bill = PurchaseBill::query()->lockForUpdate()->findOrFail($bill->id);

            if ($bill->status === PurchaseBill::STATUS_CANCELLED) {
                return;
            }

            if ($bill->payments()->whereNull('voided_at')->exists()) {
                throw ValidationException::withMessages(['status' => 'Batalkan dulu pembayarannya sebelum membatalkan tagihan.']);
            }

            foreach ($bill->items()->with('orderItem')->get() as $line) {
                if ($line->orderItem) {
                    $line->orderItem->forceFill([
                        'billed_quantity' => max(0, MaterialStock::round($line->orderItem->billed_quantity - $line->quantity)),
                    ])->save();
                }
            }

            $bill->forceFill(['status' => PurchaseBill::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        });

        event(new InventoryDocumentPosted($bill->fresh()));
    }

    /** @param  array<string, mixed>  $data */
    public function pay(PurchaseBill $bill, array $data): PurchasePayment
    {
        $payment = DB::transaction(function () use ($bill, $data) {
            $bill = PurchaseBill::query()->lockForUpdate()->findOrFail($bill->id);

            if ($bill->status === PurchaseBill::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['amount' => 'Tagihan sudah dibatalkan.']);
            }

            $amount = round((float) $data['amount'], 2);

            if ($amount - $bill->outstanding() > 0.004) {
                throw ValidationException::withMessages(['amount' => 'Pembayaran melebihi sisa tagihan (Rp '.number_format($bill->outstanding(), 0, ',', '.').').']);
            }

            $payment = $bill->payments()->create($data + ['amount' => $amount, 'user_id' => auth()->id()]);
            $bill->refreshPaymentStatus();

            return $payment;
        });

        event(new InventoryDocumentPosted($payment));

        return $payment;
    }

    public function voidPayment(PurchasePayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            if ($payment->voided_at) {
                return;
            }

            $payment->forceFill(['voided_at' => now()])->save();
            $payment->bill()->first()?->refreshPaymentStatus();
        });

        event(new InventoryDocumentPosted($payment->fresh()));
    }
}
