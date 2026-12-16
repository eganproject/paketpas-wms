<?php

namespace App\Automation;

use App\Inventory\MaterialStock;
use App\Models\Bom;
use App\Models\Material;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderOutput;
use App\Models\PurchaseOrderItem;
use App\Production\Production;
use Illuminate\Support\Facades\DB;

/**
 * Perencanaan produksi otomatis: barang jadi yang punya resep dan stoknya
 * menipis -> satu draf Perintah Produksi berisi semua kebutuhan hari itu.
 * Kebutuhan bahan dihitung dari resep (Production::saveDraft), dan bahan
 * yang tidak cukup dicatat di catatan draf. Restock otomatis (bila
 * menyala) memesan kekurangan bahan itu karena bahan yang dijatah produksi
 * terbuka sudah dikurangkan dari saldo bebasnya.
 */
class ProductionPlanner implements Automation
{
    public const ORIGIN = 'auto_plan';

    public function __construct(
        private readonly Demand $demand,
        private readonly Production $production,
    ) {}

    public function run(): array
    {
        $lookback = (int) module_setting('production_planning.lookback_days');
        $cover = (int) module_setting('production_planning.cover_days');

        $withBom = $this->demand->productsWithBom();
        if ($withBom === []) {
            return ['production_order' => null, 'outputs' => 0, 'shortages' => []];
        }

        $inProduction = $this->demand->inProduction();
        $onOrder = $this->demand->onOrder(PurchaseOrderItem::TYPE_PRODUCT);
        $boms = Bom::query()->whereIn('product_id', array_keys($withBom))->pluck('output_quantity', 'product_id');

        $outputs = [];
        foreach ($this->demand->thinProducts($lookback, $cover) as $id => $row) {
            if (! isset($withBom[$id])) {
                continue;
            }

            $need = $row->suggested() - ($inProduction[$id] ?? 0) - (int) ceil($onOrder[$id] ?? 0);

            if ($need > 0) {
                // Dibulatkan ke kelipatan hasil satu resep (mis. resep untuk 12 pcs).
                $batch = max(1, (int) ($boms[$id] ?? 1));
                $outputs[$id] = (int) (ceil($need / $batch) * $batch);
            }
        }

        if ($outputs === []) {
            return ['production_order' => null, 'outputs' => 0, 'shortages' => []];
        }

        $order = DB::transaction(fn () => $this->save($outputs));
        $shortages = $this->shortages($order);

        if ($shortages !== []) {
            $order->forceFill(['note' => mb_substr($this->note($shortages), 0, 1000)])->save();
        }

        return [
            'production_order' => $order->code,
            'outputs' => count($outputs),
            'shortages' => array_map(fn ($s) => "{$s['code']} kurang ".MaterialStock::format($s['short'])." {$s['unit']}", array_slice($shortages, 0, 20)),
        ];
    }

    /** @param  array<int, int>  $outputs  product_id => unit */
    private function save(array $outputs): ProductionOrder
    {
        $existing = ProductionOrder::query()
            ->where('origin', self::ORIGIN)->where('status', ProductionOrder::STATUS_DRAFT)
            ->lockForUpdate()->latest('id')->first();

        if ($existing) {
            // Sambung ke draf otomatis yang belum diperiksa. Bahan dihitung
            // ulang dari resep untuk semua baris.
            $merged = $existing->outputs()->get()
                ->mapWithKeys(fn (ProductionOrderOutput $line) => [(int) $line->product_id => (int) $line->planned_quantity])
                ->all();
            foreach ($outputs as $id => $quantity) {
                $merged[$id] = ($merged[$id] ?? 0) + $quantity;
            }

            return $this->production->saveDraft($existing, [], $this->lines($merged), []);
        }

        $order = $this->production->saveDraft(null, [
            'date' => today()->toDateString(),
            'note' => 'Draf otomatis dari Perencanaan Produksi. Periksa jumlah, lalu mulai produksi.',
        ], $this->lines($outputs), []);
        $order->forceFill(['origin' => self::ORIGIN])->save();

        return $order;
    }

    /** @param  array<int, int>  $outputs */
    private function lines(array $outputs): array
    {
        return collect($outputs)->map(fn ($quantity, $id) => ['product_id' => (int) $id, 'planned_quantity' => $quantity])->values()->all();
    }

    /**
     * Bahan yang tidak cukup untuk semua produksi terbuka (termasuk draf ini).
     *
     * @return list<array{code: string, unit: string, short: float}>
     */
    private function shortages(ProductionOrder $order): array
    {
        $reserved = $this->demand->reservedForProduction();
        $ids = $order->materials()->pluck('material_id')->all();

        return Material::query()->whereIn('id', $ids)->orderBy('code')->get(['id', 'code', 'unit', 'stock'])
            ->map(fn (Material $material) => [
                'code' => $material->code,
                'unit' => $material->unit,
                'short' => MaterialStock::round(($reserved[$material->id] ?? 0) - (float) $material->stock),
            ])
            ->filter(fn (array $row) => $row['short'] > 0)
            ->values()->all();
    }

    /** @param  list<array{code: string, unit: string, short: float}>  $shortages */
    private function note(array $shortages): string
    {
        return 'Draf otomatis dari Perencanaan Produksi. Bahan belum cukup: '
            .implode(', ', array_map(fn ($s) => "{$s['code']} kurang ".MaterialStock::format($s['short'])." {$s['unit']}", $shortages))
            .'. Restock otomatis (bila menyala) memesan kekurangannya.';
    }
}
