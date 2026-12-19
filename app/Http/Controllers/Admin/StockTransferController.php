<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Carton;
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
use Illuminate\Validation\ValidationException;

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
            new Middleware('can:transfers.create', only: ['carton']),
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
            $this->syncCartons($transfer, $data['cartons'] ?? []);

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
        $transfer->load(['items.product', 'fromWarehouse', 'toWarehouse', 'user', 'poster', 'cartonLinks.carton.product:id,sku,name,unit']);

        $breakdown = WarehouseStock::breakdown($transfer->items->pluck('product_id'));
        $ledger = app(\App\Locations\LocationLedger::class);
        $lots = app(\App\Lots\LotLedger::class);

        return view('admin.transfers.show', [
            'transfer' => $transfer,
            // Total berat & CBM yang dipindah (docs/BERAT-DIMENSI.md).
            'measure' => \App\Support\Measure::totalForIds($transfer->items->map(fn ($item) => [$item->product_id, $item->quantity])),
            // Modul Batch & Kedaluwarsa: batch yang ikut pindah selama masih draf.
            'pick_lots' => $transfer->isDraft() && $lots->enabled()
                ? collect($lots->suggest((int) $transfer->from_warehouse_id, $transfer->items->groupBy('product_id')->map(fn ($i) => (int) $i->sum('quantity'))->all()))
                    ->map(fn ($suggestion) => \App\Lots\LotLedger::describe($suggestion))
                : [],
            // Modul Lokasi Rak: rak ambil di gudang asal selama masih draf.
            'pick_locations' => $transfer->isDraft() && $ledger->enabled()
                ? collect($ledger->suggest((int) $transfer->from_warehouse_id, $transfer->items->groupBy('product_id')->map(fn ($i) => (int) $i->sum('quantity'))->all()))
                    ->map(fn ($suggestion) => \App\Locations\LocationLedger::describe($suggestion))
                : [],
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

        return view('admin.transfers.edit', $this->formData($transfer->load(['items.product', 'cartonLinks.carton.product:id,sku,name,unit'])));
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
            $this->syncCartons($transfer, $data['cartons'] ?? []);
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
            ->get(['id', 'sku', 'barcode', 'name', 'unit', 'stock', 'image_path', 'product_group_id', 'option1', 'type', 'is_active']);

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
            'cartons' => ['nullable', 'array', 'max:2000'],
            'cartons.*' => ['integer', 'distinct', TenantRule::exists('cartons')],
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

        $this->checkCartons($data);

        return $data;
    }

    /**
     * Cari koli dari hasil scan untuk ditambahkan ke draf pindah stok.
     * Koli harus utuh dan sedang berada di gudang asal.
     */
    public function carton(Request $request): View
    {
        $request->validate(['code' => ['required', 'string', 'max:200'], 'from' => ['nullable', 'integer']]);

        $carton = Carton::findByScan($request->string('code')->value());

        if (! $carton) {
            throw ValidationException::withMessages(['code' => 'Koli '.Carton::normalizeScan($request->string('code')->value()).' tidak ditemukan.']);
        }

        $carton->load(['product:id,sku,name,unit,type', 'warehouse:id,name']);

        if ($problem = $this->cartonProblem($carton, $request->integer('from') ?: null)) {
            throw ValidationException::withMessages(['code' => $problem]);
        }

        return view('admin.transfers.carton', ['carton' => $carton]);
    }

    /** Alasan koli tidak bisa ikut pindah dari gudang asal, atau null. */
    protected function cartonProblem(Carton $carton, ?int $fromWarehouseId): ?string
    {
        if (! $carton->isSealed()) {
            return "Koli {$carton->code} sudah dibuka. Pindahkan isinya sebagai satuan biasa.";
        }

        if ($fromWarehouseId && (int) $carton->warehouse_id !== $fromWarehouseId) {
            $where = $carton->warehouse?->name ?? 'gudang lain';

            return "Koli {$carton->code} tercatat di {$where}, bukan di gudang asal.";
        }

        return null;
    }

    /**
     * Koli yang discan harus utuh, ada di gudang asal, dan isinya sudah
     * termasuk di jumlah baris barangnya.
     *
     * @param  array<string, mixed>  $data
     */
    protected function checkCartons(array $data): void
    {
        $ids = collect($data['cartons'] ?? [])->map(fn ($id) => (int) $id)->unique();

        if ($ids->isEmpty()) {
            return;
        }

        $cartons = Carton::with(['warehouse:id,name', 'product:id,sku'])->whereIn('id', $ids->all())->get();
        $errors = [];

        foreach ($cartons as $carton) {
            if ($problem = $this->cartonProblem($carton, (int) $data['from_warehouse_id'])) {
                $errors[] = $problem;
            }
        }

        $lines = collect($this->lines($data['items']))->pluck('quantity', 'product_id');

        foreach ($cartons->groupBy('product_id') as $productId => $group) {
            $inCartons = (int) $group->sum('quantity');

            if ((int) ($lines[$productId] ?? 0) < $inCartons) {
                $errors[] = 'Jumlah '.($group->first()->product?->sku ?? 'barang').' lebih kecil dari isi koli yang discan ('.$inCartons.').';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages(['cartons' => $errors]);
        }
    }

    /** @param  array<int, int|string>  $ids */
    protected function syncCartons(StockTransfer $transfer, array $ids): void
    {
        $transfer->cartonLinks()->delete();

        foreach (collect($ids)->map(fn ($id) => (int) $id)->unique() as $id) {
            $transfer->cartonLinks()->create(['carton_id' => $id]);
        }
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
