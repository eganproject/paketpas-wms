<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\StockService;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

use Illuminate\View\View;

/**
 * Pindah stok antar gudang: draf → diproses (stok berpindah).
 */
class StockTransferController extends Controller implements HasMiddleware
{
    public function __construct(protected StockService $stock) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:transfers.view', only: ['index', 'show']),
            new Middleware('can:transfers.create', only: ['create', 'store', 'edit', 'update', 'destroy']),
            new Middleware('can:transfers.post', only: ['post']),
        ];
    }

    public function index(Request $request): View
    {
        $transfers = StockTransfer::query()
            ->with(['fromWarehouse:id,name', 'toWarehouse:id,name', 'user:id,name'])
            ->withCount('items')
            ->withSum('items', 'quantity')
            ->search($request->string('search')->trim()->value())
            ->touchingWarehouse($request->input('warehouse'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->dateBetween(DateRange::fromRequest($request))
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => 'code',
                'date' => fn ($q, $dir) => $q->orderBy('date', $dir)->orderBy('id', $dir),
                'quantity' => 'items_sum_quantity',
                'status' => 'status',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.transfers.index', [
            'transfers' => $transfers,
            'warehouses' => Warehouse::options(),
        ]);
    }

    public function create(): View
    {
        return view('admin.transfers.create', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $transfer = DB::transaction(function () use ($data) {
            $transfer = StockTransfer::create([
                'code' => StockTransfer::nextCode(),
                'date' => $data['date'],
                'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'],
                'note' => $data['note'] ?? null,
                'status' => StockTransfer::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $transfer->items()->createMany($this->lines($data['items']));

            return $transfer;
        });

        if ($request->boolean('post') && $request->user()->can('transfers.post')) {
            return $this->post($transfer);
        }

        return redirect()->route('admin.transfers.show', $transfer)
            ->with('success', "Draf {$transfer->code} disimpan.");
    }

    public function show(StockTransfer $transfer): View
    {
        $transfer->load(['items.product', 'fromWarehouse', 'toWarehouse', 'user', 'poster']);

        $breakdown = WarehouseStock::breakdown($transfer->items->pluck('product_id'));

        return view('admin.transfers.show', [
            'transfer' => $transfer,
            // Saldo gudang asal & tujuan saat ini, untuk draf yang belum diproses.
            'balances' => $transfer->items->mapWithKeys(fn ($item) => [$item->product_id => [
                'from' => (int) ($breakdown[$item->product_id][$transfer->from_warehouse_id]['stock'] ?? 0),
                'to' => (int) ($breakdown[$item->product_id][$transfer->to_warehouse_id]['stock'] ?? 0),
            ]]),
        ]);
    }

    public function edit(StockTransfer $transfer): View|RedirectResponse
    {
        if (! $transfer->isEditable()) {
            return redirect()->route('admin.transfers.show', $transfer)
                ->with('error', 'Pindah stok yang sudah diproses tidak bisa diubah.');
        }

        return view('admin.transfers.edit', $this->formData($transfer->load('items.product')));
    }

    public function update(Request $request, StockTransfer $transfer): RedirectResponse
    {
        if (! $transfer->isEditable()) {
            return back()->with('error', 'Pindah stok yang sudah diproses tidak bisa diubah.');
        }

        $data = $this->validated($request);

        DB::transaction(function () use ($transfer, $data) {
            $transfer->update([
                'date' => $data['date'],
                'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'],
                'note' => $data['note'] ?? null,
            ]);

            $transfer->items()->delete();
            $transfer->items()->createMany($this->lines($data['items']));
        });

        if ($request->boolean('post') && $request->user()->can('transfers.post')) {
            return $this->post($transfer->refresh());
        }

        return redirect()->route('admin.transfers.show', $transfer)
            ->with('success', "{$transfer->code} diperbarui.");
    }

    public function post(StockTransfer $transfer): RedirectResponse
    {
        $this->stock->postTransfer($transfer);

        return redirect()->route('admin.transfers.show', $transfer)
            ->with('success', "{$transfer->code} diproses. Stok sudah pindah gudang.");
    }

    public function destroy(StockTransfer $transfer): RedirectResponse
    {
        if (! $transfer->isEditable()) {
            return back()->with('error', 'Pindah stok yang sudah diproses tidak bisa dihapus.');
        }

        $transfer->delete();

        return redirect()->route('admin.transfers.index')->with('success', 'Draf pindah stok dihapus.');
    }

    /** @return array<string, mixed> */
    protected function formData(?StockTransfer $transfer): array
    {
        $warehouses = Warehouse::options();

        // Hanya barang biasa yang punya saldo di salah satu gudang (atau sudah
        // ada di draf ini) yang bisa dipindah.
        $products = Product::query()
            ->where('type', Product::TYPE_SINGLE)
            ->where(fn ($q) => $q->where('stock', '>', 0)
                ->when($transfer, fn ($q) => $q->orWhereIn('id', $transfer->items->pluck('product_id'))))
            ->orderBy('name')
            ->get(['id', 'sku', 'barcode', 'name', 'unit', 'stock', 'image_path', 'product_group_id', 'type', 'is_active']);

        $breakdown = WarehouseStock::breakdown($products->modelKeys());

        return [
            'transfer' => $transfer,
            'code' => $transfer?->code ?? StockTransfer::nextCode(),
            'warehouses' => $warehouses,
            'products' => $products,
            // product_id => warehouse_id => saldo layak jual
            'warehouse_stocks' => collect($breakdown)->map(fn (array $rows) => collect($rows)->map(fn ($r) => (int) $r['stock'])),
        ];
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request): array
    {
        $items = collect($request->input('items', []))
            ->filter(fn ($item) => filled($item['product_id'] ?? null))
            ->values()
            ->all();
        $request->merge(['items' => $items]);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'from_warehouse_id' => Warehouse::rule(true),
            'to_warehouse_id' => [...Warehouse::rule(true), 'different:from_warehouse_id'],
            'note' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')->where('type', Product::TYPE_SINGLE)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ], [
            'to_warehouse_id.different' => 'Gudang tujuan harus berbeda dari gudang asal.',
            'items.required' => 'Tambahkan minimal satu barang.',
        ], [
            'date' => 'tanggal',
            'from_warehouse_id' => 'gudang asal',
            'to_warehouse_id' => 'gudang tujuan',
            'items.*.product_id' => 'barang',
            'items.*.quantity' => 'jumlah',
        ]);

        return $data;
    }

    /**
     * Baris kembar digabung.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{product_id: int, quantity: int}>
     */
    protected function lines(array $items): array
    {
        return collect($items)
            ->groupBy('product_id')
            ->map(fn ($group, $productId) => [
                'product_id' => (int) $productId,
                'quantity' => (int) $group->sum('quantity'),
            ])
            ->values()
            ->all();
    }
}
