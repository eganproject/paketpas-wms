<?php

namespace App\Http\Controllers\Admin\Manufacturing;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Bom;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderOutput;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Nilai persediaan (barang jadi, bahan baku, WIP) dan HPP per barang jadi.
 */
class InventoryValuationController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:inventory-valuation.view')];
    }

    public function index(Request $request): View
    {
        $materialsOn = ModuleAccess::active(ModuleAccess::MATERIALS);
        $productionOn = ModuleAccess::active(ModuleAccess::PRODUCTION);
        $tab = in_array($request->input('tab'), ['goods', 'materials', 'hpp'], true) ? $request->input('tab') : 'goods';

        $goodsValue = round((float) Product::query()->where('type', Product::TYPE_SINGLE)->sum(\DB::raw('(stock + damaged_stock) * COALESCE(cost, 0)')), 2);
        $noCost = Product::query()->where('type', Product::TYPE_SINGLE)->where('stock', '>', 0)->where(fn ($q) => $q->whereNull('cost')->orWhere('cost', 0))->count();
        $materialsValue = $materialsOn ? round((float) Material::query()->sum(\DB::raw('stock * cost')), 2) : 0.0;
        $wipValue = $productionOn
            ? round(ProductionOrder::query()->where('status', ProductionOrder::STATUS_IN_PROGRESS)->with('materials')->get()->sum(fn ($order) => $order->wipValue()), 2)
            : 0.0;

        $data = [
            'tab' => $tab,
            'materials_enabled' => $materialsOn,
            'production_enabled' => $productionOn,
            // Modul Batch & Kedaluwarsa: HPP bisa mengikuti batch (FIFO/FEFO).
            'costing_label' => app(\App\Lots\LotLedger::class)->lotCosting()
                ? 'per batch ('.strtoupper(\App\Lots\LotLedger::method()).'); HPP barang = rata-rata batch yang tersisa'
                : 'rata-rata bergerak',
            'summary' => [
                'goods' => $goodsValue,
                'materials' => $materialsValue,
                'wip' => $wipValue,
                'total' => round($goodsValue + $materialsValue + $wipValue, 2),
                'goods_without_cost' => $noCost,
            ],
        ];

        $search = $request->string('search')->trim()->value();

        if ($tab === 'goods') {
            $data['rows'] = Product::query()
                ->where('type', Product::TYPE_SINGLE)
                ->search($search)
                ->where(fn ($q) => $q->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0))
                ->select(['id', 'sku', 'name', 'unit', 'stock', 'damaged_stock', 'cost'])
                ->selectRaw('(stock + damaged_stock) * COALESCE(cost, 0) as total_cost')
                ->orderByDesc('total_cost')
                ->tap(fn ($query) => Listing::sort($query, $request, ['name' => 'name', 'stock' => 'stock', 'cost' => 'cost', 'value' => 'total_cost']))
                ->paginate(Listing::perPage($request))->withQueryString();
        } elseif ($tab === 'materials' && $materialsOn) {
            $data['rows'] = Material::query()->search($search)->where('stock', '>', 0)
                ->select(['id', 'code', 'name', 'unit', 'stock', 'cost'])
                ->selectRaw('stock * cost as total_cost')
                ->orderByDesc('total_cost')
                ->paginate(Listing::perPage($request))->withQueryString();
        } elseif ($tab === 'hpp' && $productionOn) {
            // HPP per barang jadi: biaya standar resep (harga bahan sekarang)
            // dibanding HPP produksi terakhir dan rata-rata HPP di stok.
            $boms = Bom::query()->with(['product:id,sku,name,unit,cost,stock', 'items.material:id,cost'])
                ->when($search, fn ($q) => $q->whereHas('product', fn ($q) => $q->search($search)))
                ->get();
            $last = ProductionOrderOutput::query()
                ->whereIn('product_id', $boms->pluck('product_id'))
                ->where('good_quantity', '>', 0)
                ->whereHas('order', fn ($q) => $q->where('status', ProductionOrder::STATUS_COMPLETED))
                ->orderByDesc('id')
                ->get(['product_id', 'unit_cost', 'production_order_id'])
                ->unique('product_id')->keyBy('product_id');

            $data['rows'] = $boms->map(fn (Bom $bom) => [
                'product_id' => $bom->product_id,
                'sku' => $bom->product?->sku,
                'name' => $bom->product?->name,
                'unit' => $bom->product?->unit,
                'bom_id' => $bom->id,
                'standard_cost' => $bom->standardUnitCost(),
                'last_unit_cost' => $last->get($bom->product_id)?->unit_cost,
                'last_order_id' => $last->get($bom->product_id)?->production_order_id,
                'cost' => $bom->product?->cost,
            ])->sortBy('name')->values();
        } else {
            $data['rows'] = [];
        }

        return view('admin.reports.inventory-valuation', $data);
    }
}
