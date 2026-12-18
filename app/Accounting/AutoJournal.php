<?php

namespace App\Accounting;

use App\Models\DamagedDisposal;
use App\Models\Inbound;
use App\Models\MaterialAdjustment;
use App\Models\MaterialMovement;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductionOrder;
use App\Models\PurchaseBill;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Models\ReturnReceipt;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal otomatis dari dokumen operasional. Setiap dokumen dijurnal ulang
 * dari keadaannya sekarang, jadi membatalkan, menambah bahan, atau
 * menyelesaikan produksi cukup memanggil sync() lagi.
 *
 * Peta akun (system_key, lihat AccountChart):
 *  - Barang masuk tanpa PO   : Persediaan Barang Jadi / Ekuitas Saldo Awal Persediaan
 *                              atau Utang Usaha Lain-lain (Pengaturan Modul Akuntansi)
 *  - Penjualan (keluar)      : HPP / Persediaan; Piutang (Marketplace) / Penjualan
 *  - Retur penjualan         : Persediaan / HPP; retur pesanan marketplace
 *                              juga Retur Penjualan / Piutang Marketplace
 *  - Penyesuaian, opname,
 *    barang rusak            : Persediaan <-> Selisih & Penyesuaian Persediaan
 *  - Import barang (stok awal): Persediaan / Ekuitas Saldo Awal
 *  - Penerimaan PO           : Persediaan (bahan/barang) / Barang Diterima Belum Ditagih
 *  - Tagihan pemasok         : Barang Diterima Belum Ditagih + Ongkos Angkut + PPN Masukan
 *                              / Potongan Pembelian + Utang Usaha
 *  - Pembayaran pemasok      : Utang Usaha / Kas & Bank
 *  - Produksi                : WIP / Persediaan Bahan; Persediaan Barang Jadi / WIP
 *                              + Utang Biaya Produksi (biaya tambahan)
 *
 * Nilai persediaan barang memakai HPP saat mutasi (stock_movements.unit_cost);
 * mutasi lama tanpa nilai itu memakai HPP barang sekarang.
 */
class AutoJournal
{
    /**
     * app_settings: kapan jurnal otomatis klien terakhir dibuat ulang penuh
     * selagi modul Akuntansi menyala. Kosong = perlu dibuat ulang.
     */
    public const SYNCED_SETTING = 'accounting.journals_synced_at';

    /** @var array<int, array<string, array{0: string, 1: int}>> tenant => kunci => [tipe, id] */
    protected array $pending = [];

    public function __construct(protected JournalPoster $poster) {}

    /** Dipanggil setiap mutasi stok barang tercatat. */
    public function queueMovement(StockMovement $movement): void
    {
        $tenant = TenantContext::current()->id() ?? $movement->tenant_id;

        if ($tenant === null || ! $movement->reference_type) {
            return;
        }

        $this->pending[$tenant][$movement->reference_type.'#'.$movement->reference_id] = [$movement->reference_type, (int) $movement->reference_id];

        // Satu callback per mutasi: yang pertama memproses semuanya, sisanya
        // kosong. Transaksi yang batal membuang callback-nya, jadi tidak ada
        // penanda yang bisa tertinggal.
        DB::afterCommit(fn () => $this->flush());
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $tenant => $references) {
            TenantContext::current()->run($tenant, function () use ($references) {
                if (! JournalPoster::enabled()) {
                    return;
                }

                foreach ($references as [$type, $id]) {
                    $class = Relation::getMorphedModel($type) ?? $type;

                    if (class_exists($class) && $document = $class::query()->find($id)) {
                        $this->sync($document);
                    }
                }
            });
        }
    }

    /** Jurnal ulang satu dokumen dari keadaannya sekarang. */
    public function sync(Model $document): void
    {
        if (! JournalPoster::enabled()) {
            return;
        }

        match (true) {
            $document instanceof \App\Models\MarketplaceClaim => app(\App\Claims\ClaimJournal::class)->sync($document),
            $document instanceof PurchaseReceipt => $this->purchaseReceipt($document),
            $document instanceof PurchaseBill => $this->purchaseBill($document),
            $document instanceof PurchasePayment => $this->purchasePayment($document),
            $document instanceof ProductionOrder => $this->production($document),
            $document instanceof MaterialAdjustment => $this->materialAdjustment($document),
            $document instanceof Inbound, $document instanceof Outbound, $document instanceof ReturnReceipt,
            $document instanceof StockAdjustment, $document instanceof StockOpname, $document instanceof ProductImport,
            $document instanceof DamagedDisposal => $this->stockDocument($document),
            default => null,
        };
    }

    /**
     * Jurnal ulang semua dokumen klien aktif, mis. sesudah modul Akuntansi
     * baru dinyalakan. Jurnal umum buatan pengguna tidak disentuh.
     *
     * @return int jumlah dokumen yang diproses
     */
    public function rebuild(): int
    {
        $count = 0;

        $references = StockMovement::query()->select('reference_type', 'reference_id')->distinct()
            ->whereNotNull('reference_type')->get();
        foreach ($references as $reference) {
            $class = Relation::getMorphedModel($reference->reference_type) ?? $reference->reference_type;
            if (class_exists($class) && $document = $class::query()->find($reference->reference_id)) {
                $this->sync($document);
                $count++;
            }
        }

        foreach ([MaterialAdjustment::class, PurchaseReceipt::class, PurchaseBill::class, PurchasePayment::class, ProductionOrder::class,
            \App\Models\MarketplaceClaim::class] as $class) {
            foreach ($class::query()->lazyById(200) as $document) {
                $this->sync($document);
                $count++;
            }
        }

        // Gaji yang disetujui/dibayar sebelum modul Akuntansi menyala.
        $payroll = app(\App\Payroll\PayrollJournal::class);
        foreach (\App\Models\PayrollRun::query()->lazyById(200) as $run) {
            $payroll->sync($run);
            $count++;
        }

        // Kasbon, cicilan tunai, reimbursement dibayar langsung.
        $count += app(\App\Hr\HrJournal::class)->rebuild();

        // Tanda bahwa jurnal klien ini sudah lengkap (lihat accounting:catch-up).
        \App\Models\AppSetting::put(self::SYNCED_SETTING, now()->toIso8601String());

        return $count;
    }

    /* ------------------------------------------------------ stok barang -- */

    protected function stockDocument(Model $document): void
    {
        // Barang masuk dari PO dijurnal oleh penerimaan PO-nya, hasil
        // produksi oleh perintah produksinya.
        if ($document instanceof Inbound && $document->purchase_receipt_id) {
            $this->poster->reverse($document, 'stock');

            return;
        }

        $movements = StockMovement::query()
            ->where('reference_type', $document->getMorphClass())
            ->where('reference_id', $document->getKey())
            ->get(['product_id', 'type', 'quantity', 'unit_cost']);

        $fallback = Product::query()->whereIn('id', $movements->whereNull('unit_cost')->pluck('product_id')->unique())->pluck('cost', 'id');
        $net = round($movements->sum(function (StockMovement $movement) use ($fallback) {
            $value = $movement->quantity * (float) ($movement->unit_cost ?? $fallback[$movement->product_id] ?? 0);

            return $movement->type === 'in' ? $value : -$value;
        }), 2);

        $date = $this->documentDate($document);
        [$counter, $label] = match (true) {
            $document instanceof Inbound => [$this->inboundCounter(), "Barang masuk {$document->code}"],
            $document instanceof Outbound => ['cogs', "HPP penjualan {$document->code}"],
            $document instanceof ReturnReceipt => ['cogs', "Retur {$document->code}"],
            $document instanceof ProductImport => ['opening_balance', 'Stok dari import barang #'.$document->getKey()],
            default => ['inventory_adjustment', 'Penyesuaian persediaan '.($document->code ?? '#'.$document->getKey())],
        };

        $this->poster->post($document, $date, $label, [
            ['account' => 'inventory_goods', 'debit' => $net],
            ['account' => $counter, 'credit' => $net],
        ], 'stock');

        if ($document instanceof Outbound) {
            $this->sales($document, $date);
        }

        if ($document instanceof ReturnReceipt) {
            $this->salesReturn($document, $date);
        }
    }

    /**
     * Retur pesanan marketplace: penjualan yang sudah diakui saat paket
     * dikirim dibalik (marketplace tidak membayar paket yang kembali).
     * Nilainya sebanding unit yang kembali terhadap unit yang dikirim; bila
     * satu resi punya beberapa dokumen retur, totalnya tidak pernah melebihi
     * nilai penjualan resi itu.
     */
    protected function salesReturn(ReturnReceipt $return, string $date): void
    {
        $amount = 0.0;

        if ($return->status === ReturnReceipt::STATUS_POSTED && $return->shipment_order_id) {
            $outbound = Outbound::query()
                ->where('shipment_order_id', $return->shipment_order_id)
                ->where('status', Outbound::STATUS_POSTED)
                ->latest('id')
                ->first(['id']);

            if ($outbound) {
                $sale = (float) DB::table('shipment_order_items')->where('shipment_order_id', $return->shipment_order_id)->sum('amount');
                $shipped = (int) \App\Models\OutboundItem::query()->where('outbound_id', $outbound->id)->sum('quantity');
                $returnedUpTo = fn (bool $including) => (int) \App\Models\ReturnReceiptItem::query()
                    ->whereIn('return_receipt_id', ReturnReceipt::query()
                        ->where('shipment_order_id', $return->shipment_order_id)
                        ->where('status', ReturnReceipt::STATUS_POSTED)
                        ->where('id', $including ? '<=' : '<', $return->id)
                        ->select('id'))
                    ->sum('quantity');

                if ($sale > 0 && $shipped > 0) {
                    $share = fn (int $units) => $sale * min(1, $units / $shipped);
                    $amount = round($share($returnedUpTo(true)) - $share($returnedUpTo(false)), 2);
                }
            }
        }

        $this->poster->post($return, $date, "Retur penjualan {$return->code}", [
            ['account' => 'sales_returns', 'debit' => $amount],
            ['account' => 'marketplace_receivable', 'credit' => $amount],
        ], 'sales_return');
    }

    /**
     * Akun lawan barang masuk tanpa PO (Pengaturan Modul > Akuntansi).
     * Bukan lagi Barang Diterima Belum Ditagih: barang ini tidak pernah
     * punya tagihan pemasok, jadi saldonya akan menggantung selamanya.
     */
    protected function inboundCounter(): string
    {
        $key = (string) module_setting(\App\Modules\Definitions\Accounting::INBOUND_COUNTER);

        return array_key_exists($key, \App\Modules\Definitions\Accounting::INBOUND_COUNTER_OPTIONS) ? $key : 'opening_inventory_equity';
    }

    protected function sales(Outbound $outbound, string $date): void
    {
        $amount = 0.0;
        $account = 'receivable';

        if ($outbound->status === Outbound::STATUS_POSTED) {
            if ($outbound->shipment_order_id) {
                $amount = (float) DB::table('shipment_order_items')->where('shipment_order_id', $outbound->shipment_order_id)->sum('amount');
                $account = 'marketplace_receivable';
            } else {
                $amount = (float) ($outbound->sale_amount ?? 0);
            }
        }

        $this->poster->post($outbound, $date, "Penjualan {$outbound->code}", [
            ['account' => $account, 'debit' => $amount],
            ['account' => 'sales', 'credit' => $amount],
        ], 'sales');
    }

    protected function documentDate(Model $document): string
    {
        $date = $document->getAttribute('date') ?? $document->getAttribute('posted_at') ?? $document->getAttribute('created_at') ?? now();

        return \Illuminate\Support\Carbon::parse($date)->toDateString();
    }

    /* ------------------------------------------------------- bahan baku -- */

    protected function materialAdjustment(MaterialAdjustment $adjustment): void
    {
        $movements = $this->materialMovements($adjustment);
        $counter = $adjustment->reason === 'opening' ? 'opening_balance' : 'inventory_adjustment';
        $net = round($movements->sum(fn (MaterialMovement $m) => $m->type === 'in' ? $m->total_cost : -$m->total_cost), 2);

        $this->poster->post($adjustment, $adjustment->date, "Penyesuaian bahan {$adjustment->code}", [
            ['account' => 'inventory_materials', 'debit' => $net],
            ['account' => $counter, 'credit' => $net],
        ]);
    }

    protected function materialMovements(Model $reference)
    {
        return MaterialMovement::query()
            ->where('reference_type', $reference->getMorphClass())
            ->where('reference_id', $reference->getKey())
            ->get(['type', 'total_cost']);
    }

    /* -------------------------------------------------------- pembelian -- */

    protected function purchaseReceipt(PurchaseReceipt $receipt): void
    {
        $items = $receipt->items()->with('orderItem:id,item_type')->get();
        $materials = round($items->filter(fn ($item) => $item->orderItem?->item_type === 'material')->sum(fn ($item) => $item->quantity * $item->unit_price), 2);
        $goods = round($items->filter(fn ($item) => $item->orderItem?->item_type !== 'material')->sum(fn ($item) => $item->quantity * $item->unit_price), 2);

        $this->poster->post($receipt, $receipt->date, "Penerimaan pembelian {$receipt->code}", [
            ['account' => 'inventory_materials', 'debit' => $materials],
            ['account' => 'inventory_goods', 'debit' => $goods],
            ['account' => 'grni', 'credit' => $materials + $goods],
        ]);
    }

    protected function purchaseBill(PurchaseBill $bill): void
    {
        if ($bill->status === PurchaseBill::STATUS_CANCELLED) {
            $this->poster->reverse($bill);

            return;
        }

        $this->poster->post($bill, $bill->date, "Tagihan pemasok {$bill->code}".($bill->invoice_number ? " ({$bill->invoice_number})" : ''), [
            ['account' => 'grni', 'debit' => $bill->subtotal],
            ['account' => 'freight_in', 'debit' => $bill->shipping_cost],
            ['account' => 'input_vat', 'debit' => $bill->tax],
            ['account' => 'purchase_discount', 'credit' => $bill->discount],
            ['account' => 'accounts_payable', 'credit' => $bill->total],
        ]);
    }

    protected function purchasePayment(PurchasePayment $payment): void
    {
        if ($payment->voided_at) {
            $this->poster->reverse($payment);

            return;
        }

        $code = PurchaseBill::query()->whereKey($payment->purchase_bill_id)->value('code');

        $this->poster->post($payment, $payment->date, "Pembayaran tagihan {$code}", [
            ['account' => 'accounts_payable', 'debit' => $payment->amount],
            ['account' => 'cash', 'credit' => $payment->amount],
        ]);
    }

    /* --------------------------------------------------------- produksi -- */

    protected function production(ProductionOrder $order): void
    {
        $materials = $order->materials()->get();
        $issued = round($materials->sum('issued_cost'), 2);
        $returned = round($materials->sum('returned_cost'), 2);

        $this->poster->post($order, $order->started_at ?? $order->date, "Bahan keluar ke produksi {$order->code}", [
            ['account' => 'inventory_wip', 'debit' => $issued],
            ['account' => 'inventory_materials', 'credit' => $issued],
        ], 'wip');

        $lines = [
            ['account' => 'inventory_materials', 'debit' => $returned],
            ['account' => 'inventory_wip', 'credit' => $returned],
        ];
        $date = $order->cancelled_at ?? $order->completed_date ?? $order->date;

        if ($order->status === ProductionOrder::STATUS_COMPLETED) {
            $consumed = round($issued - $returned, 2);
            $outputs = $order->outputs()->get(['reject_quantity', 'unit_cost', 'total_cost']);
            $goods = round((float) $outputs->sum('total_cost'), 2);
            // Unit cacat masuk karantina dengan nilai HPP hasilnya, sama
            // seperti laporan nilai persediaan menilai stok karantina. Nilai
            // itu mengurangi rugi produksi; bila nanti dibuang, selisihnya
            // jadi beban selisih persediaan saat itu.
            $rejects = round((float) $outputs->sum(fn ($output) => $output->reject_quantity * (float) $output->unit_cost), 2);
            $loss = round($consumed + $order->extra_cost - $goods - $rejects, 2);

            $lines[] = ['account' => 'inventory_goods', 'debit' => $goods + $rejects];
            $lines[] = ['account' => 'production_loss', 'debit' => $loss];
            $lines[] = ['account' => 'inventory_wip', 'credit' => $consumed];
            $lines[] = ['account' => 'production_cost_payable', 'credit' => $order->extra_cost];
        }

        $this->poster->post($order, $date, ($order->status === ProductionOrder::STATUS_CANCELLED ? 'Produksi dibatalkan ' : 'Hasil produksi ').$order->code, $lines, 'completion');
    }
}
