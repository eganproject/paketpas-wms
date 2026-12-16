<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Daftar gudang dan saldo barang per gudang. Lihat docs/MULTI-GUDANG.md.
 */
class WarehouseController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:warehouses.view', only: ['index', 'show']),
            new Middleware('can:warehouses.manage', only: ['store', 'update', 'makeDefault']),
        ];
    }

    public function index(): View
    {
        Warehouse::default();

        $totals = WarehouseStock::query()
            ->toBase()
            ->selectRaw('warehouse_id, SUM(stock) as units, SUM(damaged_stock) as damaged, SUM(CASE WHEN stock > 0 THEN 1 ELSE 0 END) as skus')
            ->groupBy('warehouse_id')
            ->get()
            ->keyBy('warehouse_id');

        // Selisih total vs jumlah per gudang (saldo lama) dihitung milik gudang default.
        $defaultId = Warehouse::defaultId();
        $driftUnits = (int) Product::query()->sum('stock') - (int) $totals->sum('units');
        $driftDamaged = (int) Product::query()->sum('damaged_stock') - (int) $totals->sum('damaged');

        $warehouses = Warehouse::query()->ordered()->get()->map(function (Warehouse $warehouse) use ($totals, $defaultId, $driftUnits, $driftDamaged) {
            $row = $totals->get($warehouse->id);
            $isDefault = $warehouse->id === $defaultId;

            $warehouse->setAttribute('units', (int) ($row->units ?? 0) + ($isDefault ? $driftUnits : 0));
            $warehouse->setAttribute('damaged_units', (int) ($row->damaged ?? 0) + ($isDefault ? $driftDamaged : 0));
            $warehouse->setAttribute('sku_count', (int) ($row->skus ?? 0));

            return $warehouse;
        });

        return view('admin.warehouses.index', ['warehouses' => $warehouses]);
    }

    /** Saldo barang di satu gudang. */
    public function show(Request $request, Warehouse $warehouse): View
    {
        $search = $request->string('search')->trim()->value();
        $isDefault = $warehouse->is_default;

        $products = Product::query()
            ->where('type', Product::TYPE_SINGLE)
            ->search($search)
            // Gudang lain: hanya barang yang pernah punya saldo di sana.
            ->when(! $isDefault, fn ($q) => $q->whereIn('id', WarehouseStock::query()->select('product_id')->where('warehouse_id', $warehouse->id)))
            ->orderBy('name')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $breakdown = WarehouseStock::breakdown($products->getCollection()->modelKeys());

        $products->getCollection()->each(function (Product $product) use ($breakdown, $warehouse) {
            $mine = $breakdown[$product->id][$warehouse->id] ?? ['stock' => 0, 'damaged_stock' => 0];
            $product->setAttribute('warehouse_stock', $mine['stock']);
            $product->setAttribute('warehouse_damaged_stock', $mine['damaged_stock']);
        });

        return view('admin.warehouses.show', [
            'warehouse' => $warehouse,
            'products' => $products,
            'warehouses' => Warehouse::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $warehouse = Warehouse::create($data);

        return redirect()->route('admin.warehouses.index')
            ->with('success', "Gudang {$warehouse->name} ditambahkan.");
    }

    public function update(Request $request, Warehouse $warehouse): RedirectResponse
    {
        $data = $this->validated($request, $warehouse);

        if ($warehouse->is_default && array_key_exists('is_active', $data) && ! $data['is_active']) {
            return back()->with('error', 'Gudang default tidak bisa dinonaktifkan. Jadikan gudang lain default dulu.');
        }

        $warehouse->update($data);

        return redirect()->route('admin.warehouses.index')
            ->with('success', "Gudang {$warehouse->name} diperbarui.");
    }

    public function makeDefault(Warehouse $warehouse): RedirectResponse
    {
        $warehouse->makeDefault();

        return redirect()->route('admin.warehouses.index')
            ->with('success', "{$warehouse->name} sekarang gudang default.");
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Warehouse $warehouse = null): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        return $request->validate([
            'code' => ['required', 'string', 'max:20', 'alpha_dash', TenantRule::unique('warehouses', 'code')->ignore($warehouse)],
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ], [], ['code' => 'kode', 'name' => 'nama', 'address' => 'alamat']);
    }
}
