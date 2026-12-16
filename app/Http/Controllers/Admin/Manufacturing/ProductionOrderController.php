<?php

namespace App\Http\Controllers\Admin\Manufacturing;

use App\Http\Controllers\Controller;
use App\Models\Bom;
use App\Models\Material;
use App\Models\MaterialWarehouseStock;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Warehouse;
use App\Production\Production;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProductionOrderController extends Controller implements HasMiddleware
{
    public function __construct(protected Production $production) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:production-orders.view', only: ['index', 'show']),
            new Middleware('can:production-orders.create', only: ['create', 'store', 'edit', 'update', 'destroy']),
            new Middleware('can:production-orders.process', only: ['start', 'issue', 'completeForm', 'complete', 'cancel']),
        ];
    }

    public function index(Request $request): View
    {
        $orders = ProductionOrder::query()
            ->with(['outputs.product:id,sku,name', 'materials', 'warehouse:id,name'])
            ->search($request->string('search')->trim()->value())
            ->inWarehouse($request->input('warehouse'))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->tap(fn ($query) => DateRange::constrain($query, 'date', $request->input('from'), $request->input('to')))
            // Lewat target: belum selesai dan tanggal targetnya sudah lewat.
            ->when($request->boolean('late'), fn ($query) => $query
                ->whereIn('status', [ProductionOrder::STATUS_DRAFT, ProductionOrder::STATUS_IN_PROGRESS])
                ->whereNotNull('target_date')->where('target_date', '<', today()->toDateString()))
            ->latest('date')->latest('id')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $wip = ProductionOrder::query()->where('status', ProductionOrder::STATUS_IN_PROGRESS)->with('materials')->get();

        return view('admin.production-orders.index', [
            'orders' => $orders,
            'summary' => [
                'draft' => ProductionOrder::query()->where('status', ProductionOrder::STATUS_DRAFT)->count(),
                'in_progress' => $wip->count(),
                'wip_value' => round($wip->sum(fn ($order) => $order->wipValue()), 2),
                'completed_month' => ProductionOrder::query()->where('status', ProductionOrder::STATUS_COMPLETED)
                    ->whereDate('completed_date', '>=', today()->startOfMonth())->count(),
            ],
            'statuses' => MaterialAdjustmentController::options(ProductionOrder::STATUSES),
            'warehouses' => Warehouse::options(),
        ]);
    }

    public function create(): View
    {
        return view('admin.production-orders.create', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        [$header, $outputs, $materials] = $this->validated($request);
        $order = $this->production->saveDraft(null, $header, $outputs, $materials);

        return redirect()->route('admin.production-orders.show', $order)->with('success', "Rencana produksi {$order->code} tersimpan.");
    }

    public function show(ProductionOrder $productionOrder): View
    {
        $productionOrder->load([
            'outputs.product:id,sku,name,unit,stock,cost',
            'materials.material:id,code,name,unit,stock,cost',
            'user:id,name', 'warehouse:id,name',
        ]);

        $options = $productionOrder->isInProgress()
            ? Material::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'stock'])
            : collect();

        // "available" = saldo di gudang produksi ini (stock = total semua gudang).
        $warehouseId = $productionOrder->warehouseId();
        $materials = $productionOrder->materials->pluck('material')->filter()->concat($options);
        $levels = MaterialWarehouseStock::breakdown($materials->pluck('id'));
        $materials->each(fn (Material $m) => $m->setAttribute('available', (float) ($levels[$m->id][$warehouseId] ?? 0)));

        return view('admin.production-orders.show', [
            'order' => $productionOrder,
            'materials' => $options,
            'warehouse_name' => Warehouse::isMulti() ? $productionOrder->warehouse?->name : null,
        ]);
    }

    public function edit(ProductionOrder $productionOrder): View|RedirectResponse
    {
        if (! $productionOrder->isDraft()) {
            return redirect()->route('admin.production-orders.show', $productionOrder)->with('error', 'Produksi yang sudah berjalan tidak bisa diubah.');
        }

        return view('admin.production-orders.edit', $this->formData($productionOrder));
    }

    public function update(Request $request, ProductionOrder $productionOrder): RedirectResponse
    {
        [$header, $outputs, $materials] = $this->validated($request);
        $this->production->saveDraft($productionOrder, $header, $outputs, $materials);

        return redirect()->route('admin.production-orders.show', $productionOrder)->with('success', 'Rencana produksi diperbarui.');
    }

    public function destroy(ProductionOrder $productionOrder): RedirectResponse
    {
        if (! $productionOrder->isDraft()) {
            return back()->with('error', 'Hanya rencana produksi yang bisa dihapus. Produksi yang berjalan dibatalkan.');
        }

        $productionOrder->delete();

        return redirect()->route('admin.production-orders.index')->with('success', 'Rencana produksi dihapus.');
    }

    public function start(Request $request, ProductionOrder $productionOrder): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'issues' => ['nullable', 'array'],
            'issues.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [], ['date' => 'tanggal']);

        $issues = collect($data['issues'] ?? [])->reject(fn ($value) => $value === null || $value === '')->map(fn ($value) => (float) $value)->all();
        $this->production->start($productionOrder, $data['date'], $issues);

        return back()->with('success', "Bahan sudah keluar ke produksi. {$productionOrder->code} sekarang Sedang Diproduksi (WIP).");
    }

    public function issue(Request $request, ProductionOrder $productionOrder): RedirectResponse
    {
        $data = $request->validate([
            'material_id' => ['required', 'integer', Rule::exists('materials', 'id')->where('tenant_id', TenantContext::current()->require())],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ], [], ['material_id' => 'bahan', 'quantity' => 'jumlah', 'date' => 'tanggal']);

        $this->production->issueMore($productionOrder, (int) $data['material_id'], (float) $data['quantity'], $data['date']);

        return back()->with('success', 'Bahan tambahan sudah keluar ke produksi.');
    }

    public function completeForm(ProductionOrder $productionOrder): View|RedirectResponse
    {
        if (! $productionOrder->isInProgress()) {
            return redirect()->route('admin.production-orders.show', $productionOrder)->with('error', 'Hanya produksi yang sedang berjalan yang bisa diselesaikan.');
        }

        $productionOrder->load(['outputs.product:id,sku,name,unit', 'materials.material:id,code,name,unit']);
        $boms = Bom::query()->whereIn('product_id', $productionOrder->outputs->pluck('product_id'))->get(['product_id', 'output_quantity', 'extra_cost']);

        return view('admin.production-orders.complete', [
            'order' => $productionOrder,
            // Saran biaya tambahan dari resep: biaya per unit x rencana.
            'suggested_extra_cost' => round($productionOrder->outputs->sum(fn ($output) => ($boms->firstWhere('product_id', $output->product_id)?->extra_cost ?? 0) * $output->planned_quantity), 2),
        ]);
    }

    public function complete(Request $request, ProductionOrder $productionOrder): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'extra_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'outputs' => ['required', 'array'],
            'outputs.*.good_quantity' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'outputs.*.reject_quantity' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'materials' => ['nullable', 'array'],
            'materials.*.returned_quantity' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'materials.*.scrap_quantity' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [], ['date' => 'tanggal selesai', 'extra_cost' => 'biaya tambahan']);

        $this->production->complete($productionOrder, $data['date'], (float) ($data['extra_cost'] ?? 0), $data['outputs'], $data['materials'] ?? []);

        return redirect()->route('admin.production-orders.show', $productionOrder)->with('success', "Produksi {$productionOrder->code} selesai. Hasil sudah masuk stok.");
    }

    public function cancel(ProductionOrder $productionOrder): RedirectResponse
    {
        $this->production->cancel($productionOrder, today()->toDateString());

        return back()->with('success', "Produksi {$productionOrder->code} dibatalkan. Bahan yang sudah keluar kembali ke stok.");
    }

    /** @return array<string, mixed> */
    protected function formData(?ProductionOrder $order): array
    {
        $order?->load(['outputs.product:id,sku,name,unit', 'materials.material:id,code,name,unit,stock']);

        return [
            'order' => $order,
            'code' => $order?->code ?? ProductionOrder::nextCode(),
            'products' => Product::query()->where('type', Product::TYPE_SINGLE)->where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name', 'unit']),
            'materials' => Material::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'stock', 'cost']),
            'boms' => Bom::query()->with('items:id,bom_id,material_id,quantity')->get(['id', 'product_id', 'output_quantity', 'extra_cost']),
            'warehouses' => Warehouse::options(),
            // material_id => warehouse_id => saldo: stok bahan di gudang produksi terpilih.
            'warehouse_stocks' => MaterialWarehouseStock::breakdown(Material::query()->where('is_active', true)->pluck('id')),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, int>>, 2: list<array<string, mixed>>} */
    protected function validated(Request $request): array
    {
        $tenant = TenantContext::current()->require();
        $data = $request->validate([
            'warehouse_id' => Warehouse::rule(),
            'date' => ['required', 'date'],
            'target_date' => ['nullable', 'date', 'after_or_equal:date'],
            'note' => ['nullable', 'string', 'max:1000'],
            'outputs' => ['required', 'array', 'min:1', 'max:100'],
            'outputs.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('tenant_id', $tenant)],
            'outputs.*.planned_quantity' => ['required', 'integer', 'min:1', 'max:10000000'],
            'materials' => ['nullable', 'array', 'max:200'],
            'materials.*.material_id' => ['required', 'integer', 'distinct', Rule::exists('materials', 'id')->where('tenant_id', $tenant)],
            'materials.*.planned_quantity' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ], [
            'outputs.required' => 'Tambahkan minimal satu barang jadi.',
            'outputs.*.product_id.distinct' => 'Barang yang sama dipilih dua kali.',
            'materials.*.material_id.distinct' => 'Bahan yang sama dipilih dua kali.',
        ], ['date' => 'tanggal', 'target_date' => 'target selesai', 'outputs.*.planned_quantity' => 'jumlah rencana', 'materials.*.planned_quantity' => 'jumlah bahan']);

        return [
            collect($data)->only(['warehouse_id', 'date', 'target_date', 'note'])->all(),
            collect($data['outputs'])->map(fn ($line) => ['product_id' => (int) $line['product_id'], 'planned_quantity' => (int) $line['planned_quantity']])->values()->all(),
            collect($data['materials'] ?? [])->map(fn ($line) => ['material_id' => (int) $line['material_id'], 'planned_quantity' => (float) $line['planned_quantity']])->values()->all(),
        ];
    }
}
