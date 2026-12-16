<?php

namespace App\Production;

use App\Events\InventoryDocumentPosted;
use App\Inventory\MaterialStock;
use App\Inventory\ProductCost;
use App\Models\Bom;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\ProductionOrderOutput;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bisnis perintah produksi.
 *
 *  Rencana  --start-->  WIP  --complete-->  Selesai
 *     \                  \--cancel--> Batal (bahan yang keluar kembali)
 *      \--cancel--> Batal
 */
class Production
{
    public function __construct(
        protected MaterialStock $materials,
        protected StockService $stock,
        protected ProductCost $productCost,
    ) {}

    /**
     * Simpan rencana produksi. Bila $materials kosong, kebutuhan bahan
     * dihitung dari resep tiap barang jadi.
     *
     * @param  array<string, mixed>  $header
     * @param  list<array{product_id: int, planned_quantity: int}>  $outputs
     * @param  list<array{material_id: int, planned_quantity: float}>  $materials
     */
    public function saveDraft(?ProductionOrder $order, array $header, array $outputs, array $materials): ProductionOrder
    {
        if ($order && ! $order->isDraft()) {
            throw ValidationException::withMessages(['status' => 'Produksi yang sudah berjalan tidak bisa diubah.']);
        }

        $products = Product::query()->whereIn('id', collect($outputs)->pluck('product_id'))->get()->keyBy('id');
        foreach ($products as $product) {
            if ($product->isBundle()) {
                throw ValidationException::withMessages(['outputs' => "{$product->sku} adalah paket bundling dan tidak bisa diproduksi langsung."]);
            }
        }

        if ($materials === []) {
            $materials = collect($this->requirements($outputs))
                ->map(fn ($quantity, $id) => ['material_id' => $id, 'planned_quantity' => $quantity])
                ->values()->all();
        }

        return DB::transaction(function () use ($order, $header, $outputs, $materials) {
            $order ??= new ProductionOrder(['code' => ProductionOrder::nextCode(), 'user_id' => auth()->id()]);
            $order->fill($header);
            $order->status ??= ProductionOrder::STATUS_DRAFT;
            $order->save();

            $order->outputs()->delete();
            $order->materials()->delete();

            foreach ($outputs as $line) {
                $order->outputs()->create([
                    'product_id' => $line['product_id'],
                    'planned_quantity' => (int) $line['planned_quantity'],
                ]);
            }

            foreach ($materials as $line) {
                $order->materials()->create([
                    'material_id' => $line['material_id'],
                    'planned_quantity' => MaterialStock::round((float) $line['planned_quantity']),
                ]);
            }

            return $order;
        });
    }

    /**
     * Kebutuhan bahan dari resep.
     *
     * @param  list<array{product_id: int, planned_quantity: int}>  $outputs
     * @return array<int, float> material_id => jumlah
     */
    public function requirements(array $outputs): array
    {
        $boms = Bom::query()->with('items')->whereIn('product_id', collect($outputs)->pluck('product_id'))->get()->keyBy('product_id');
        $needs = [];

        foreach ($outputs as $line) {
            foreach ($boms->get($line['product_id'])?->materialsFor((int) $line['planned_quantity']) ?? [] as $materialId => $quantity) {
                $needs[$materialId] = MaterialStock::round(($needs[$materialId] ?? 0) + $quantity);
            }
        }

        return $needs;
    }

    /**
     * Keluarkan bahan dari gudang ke produksi: status menjadi WIP.
     *
     * @param  array<int, float>  $issues  production_order_material_id => jumlah (kosong = sesuai rencana)
     */
    public function start(ProductionOrder $order, string $date, array $issues = []): void
    {
        DB::transaction(function () use ($order, $date, $issues) {
            $order = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! $order->isDraft()) {
                throw ValidationException::withMessages(['status' => 'Produksi ini sudah dimulai.']);
            }

            if (! $order->outputs()->exists()) {
                throw ValidationException::withMessages(['outputs' => 'Tambahkan barang jadi yang akan diproduksi.']);
            }

            $lines = $order->materials()->get();
            $quantities = $lines->mapWithKeys(fn (ProductionOrderMaterial $line) => [
                $line->id => MaterialStock::round((float) ($issues[$line->id] ?? $line->planned_quantity)),
            ]);

            $needs = [];
            foreach ($lines as $line) {
                if ($quantities[$line->id] > 0) {
                    $needs[$line->material_id] = ($needs[$line->material_id] ?? 0) + $quantities[$line->id];
                }
            }
            $this->materials->assertAvailable($needs, 'materials', $order->warehouseId());

            foreach ($lines as $line) {
                $this->issueLine($order, $line, $quantities[$line->id], $date);
            }

            $order->forceFill(['status' => ProductionOrder::STATUS_IN_PROGRESS, 'started_at' => now()])->save();
        });

        event(new InventoryDocumentPosted($order->fresh()));
    }

    /** Tambah bahan ke produksi yang sedang berjalan (mis. kain kurang). */
    public function issueMore(ProductionOrder $order, int $materialId, float $quantity, string $date): void
    {
        DB::transaction(function () use ($order, $materialId, $quantity, $date) {
            $order = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! $order->isInProgress()) {
                throw ValidationException::withMessages(['status' => 'Bahan hanya bisa ditambah saat produksi berjalan.']);
            }

            $this->materials->assertAvailable([$materialId => $quantity], 'quantity', $order->warehouseId());
            $line = $order->materials()->firstOrCreate(['material_id' => $materialId], ['planned_quantity' => 0]);
            $this->issueLine($order, $line, $quantity, $date);
        });

        event(new InventoryDocumentPosted($order->fresh()));
    }

    protected function issueLine(ProductionOrder $order, ProductionOrderMaterial $line, float $quantity, string $date): void
    {
        if ($quantity <= 0) {
            return;
        }

        $movement = $this->materials->out($line->material_id, $quantity, $order, "Bahan keluar ke produksi {$order->code}", $date);

        $line->forceFill([
            'issued_quantity' => MaterialStock::round($line->issued_quantity + $quantity),
            'issued_cost' => round($line->issued_cost + $movement->total_cost, 2),
        ])->save();
    }

    /**
     * Selesaikan produksi.
     *
     * @param  array<int, array{good_quantity: int, reject_quantity: int}>  $outputs  output_id => hasil
     * @param  array<int, array{returned_quantity: float, scrap_quantity: float}>  $materials  material line id => sisa
     */
    public function complete(ProductionOrder $order, string $date, float $extraCost, array $outputs, array $materials): void
    {
        DB::transaction(function () use ($order, $date, $extraCost, $outputs, $materials) {
            $order = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! $order->isInProgress()) {
                throw ValidationException::withMessages(['status' => 'Hanya produksi yang sedang berjalan yang bisa diselesaikan.']);
            }

            $outputLines = $order->outputs()->with('product')->get();
            $materialLines = $order->materials()->with('material:id,name,unit')->get();
            $errors = [];

            foreach ($outputLines as $line) {
                $line->good_quantity = max(0, (int) ($outputs[$line->id]['good_quantity'] ?? 0));
                $line->reject_quantity = max(0, (int) ($outputs[$line->id]['reject_quantity'] ?? 0));
            }

            if ($outputLines->sum(fn ($line) => $line->good_quantity + $line->reject_quantity) <= 0) {
                $errors['outputs'] = 'Isi jumlah hasil produksi. Bila produksi gagal total, batalkan saja.';
            }

            foreach ($materialLines as $line) {
                $returned = MaterialStock::round((float) ($materials[$line->id]['returned_quantity'] ?? 0));
                $scrap = MaterialStock::round((float) ($materials[$line->id]['scrap_quantity'] ?? 0));

                if ($returned < 0 || $scrap < 0 || $returned + $scrap - $line->issued_quantity > MaterialStock::EPSILON) {
                    $errors["materials.{$line->id}"] = sprintf(
                        '%s: sisa kembali + scrap (%s) melebihi bahan yang keluar (%s %s).',
                        $line->material?->name, MaterialStock::format($returned + $scrap), MaterialStock::format($line->issued_quantity), $line->material?->unit,
                    );
                }

                $line->returned_quantity = $returned;
                $line->scrap_quantity = $scrap;
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            // Sisa bahan kembali ke gudang dengan harga saat keluar.
            foreach ($materialLines as $line) {
                if ($line->returned_quantity > 0) {
                    $unitCost = $line->issued_quantity > 0 ? $line->issued_cost / $line->issued_quantity : 0;
                    $movement = $this->materials->in($line->material_id, $line->returned_quantity, $unitCost, $order, "Sisa bahan kembali dari produksi {$order->code}", $date);
                    $line->returned_cost = $movement->total_cost;
                }

                $line->save();
            }

            $materialCost = round($materialLines->sum(fn (ProductionOrderMaterial $line) => $line->consumedCost()), 2);
            $totalCost = round($materialCost + $extraCost, 2);
            $this->allocate($outputLines, $totalCost);

            $before = Product::query()->whereIn('id', $outputLines->pluck('product_id'))->pluck('stock', 'id');

            foreach ($outputLines as $line) {
                $line->save();
            }

            $this->stock->postProductionOutput($order, $outputLines);

            foreach ($outputLines as $line) {
                if ($line->good_quantity > 0) {
                    $product = Product::query()->findOrFail($line->product_id);
                    $this->productCost->receive($product, (int) $before[$line->product_id], $line->good_quantity, $line->unit_cost);
                    $before[$line->product_id] = (int) $before[$line->product_id] + $line->good_quantity;
                }
            }

            $order->forceFill([
                'status' => ProductionOrder::STATUS_COMPLETED,
                'extra_cost' => round($extraCost, 2),
                'material_cost' => $materialCost,
                'total_cost' => $totalCost,
                'completed_date' => $date,
                'completed_at' => now(),
            ])->save();
        });

        event(new InventoryDocumentPosted($order->fresh()));
    }

    /**
     * Bagi biaya produksi ke hasil bagus, menurut biaya standar resep tiap
     * barang (tanpa resep: rata per unit). Hasil cacat tidak diberi nilai;
     * biayanya ditanggung hasil bagus. Bila tidak ada hasil bagus sama
     * sekali, biaya menjadi kerugian produksi (tidak masuk HPP).
     *
     * @param  \Illuminate\Support\Collection<int, ProductionOrderOutput>  $lines
     */
    protected function allocate($lines, float $totalCost): void
    {
        $boms = Bom::query()->with('items.material:id,cost')->whereIn('product_id', $lines->pluck('product_id'))->get()->keyBy('product_id');
        $weights = $lines->mapWithKeys(function (ProductionOrderOutput $line) use ($boms) {
            $standard = $boms->get($line->product_id)?->standardUnitCost() ?? 0;

            return [$line->id => $line->good_quantity * ($standard > 0 ? $standard : 1)];
        });
        $sum = $weights->sum();
        $remaining = $totalCost;
        $withGood = $lines->filter(fn ($line) => $line->good_quantity > 0)->values();

        foreach ($lines as $line) {
            $line->unit_cost = 0;
            $line->total_cost = 0;
        }

        foreach ($withGood as $index => $line) {
            $share = $index === $withGood->count() - 1
                ? $remaining
                : round($totalCost * $weights[$line->id] / $sum, 2);
            $remaining = round($remaining - $share, 2);

            $line->total_cost = $share;
            $line->unit_cost = round($share / $line->good_quantity, 4);
        }
    }

    public function cancel(ProductionOrder $order, string $date): void
    {
        DB::transaction(function () use ($order, $date) {
            $order = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! in_array($order->status, [ProductionOrder::STATUS_DRAFT, ProductionOrder::STATUS_IN_PROGRESS], true)) {
                throw ValidationException::withMessages(['status' => 'Produksi yang sudah selesai atau batal tidak bisa dibatalkan.']);
            }

            if ($order->isInProgress()) {
                foreach ($order->materials()->get() as $line) {
                    $back = $line->consumedQuantity();

                    if ($back > 0) {
                        $unitCost = $line->issued_quantity > 0 ? $line->issued_cost / $line->issued_quantity : 0;
                        $this->materials->in($line->material_id, $back, $unitCost, $order, "Produksi {$order->code} dibatalkan, bahan kembali", $date);
                        $line->forceFill([
                            'returned_quantity' => MaterialStock::round($line->returned_quantity + $back),
                            // Semua bahan kembali: nilainya persis nilai yang keluar.
                            'returned_cost' => $line->issued_cost,
                        ])->save();
                    }
                }
            }

            $order->forceFill(['status' => ProductionOrder::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        });

        event(new InventoryDocumentPosted($order->fresh()));
    }
}
