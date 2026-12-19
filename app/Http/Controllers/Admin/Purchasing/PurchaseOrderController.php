<?php

namespace App\Http\Controllers\Admin\Purchasing;

use App\Billing\ModuleAccess;
use App\Http\Controllers\Admin\Manufacturing\MaterialAdjustmentController;
use App\Http\Controllers\Controller;
use App\Models\Material;
use App\Models\Product;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Purchasing\PurchaseOrderShare;
use App\Purchasing\Purchasing;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseOrderController extends Controller implements HasMiddleware
{
    public function __construct(protected Purchasing $purchasing) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:purchase-orders.view', only: ['index', 'show', 'pdf']),
            new Middleware('can:purchase-orders.create', only: ['create', 'store', 'edit', 'update', 'destroy']),
            new Middleware('can:purchase-orders.update', only: ['place', 'cancel', 'close']),
            new Middleware('can:purchase-orders.receive', only: ['receiveForm', 'receive']),
            new Middleware('can:purchase-bills.create', only: ['billForm', 'bill']),
        ];
    }

    public function index(Request $request): View
    {
        $base = PurchaseOrder::query()
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->when($request->filled('supplier'), fn ($query) => $query->where('supplier_id', $request->integer('supplier')))
            ->inWarehouse($request->input('warehouse'))
            ->tap(fn ($query) => DateRange::constrain($query, 'date', $request->input('from'), $request->input('to')));

        $orders = (clone $base)
            ->with(['supplier:id,code,name', 'warehouse:id,name'])
            ->withCount('items')
            ->latest('date')->latest('id')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => 'code', 'date' => 'date', 'total' => 'total', 'status' => 'status',
            ]))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.purchase-orders.index', [
            'orders' => $orders,
            'summary' => [
                'open' => PurchaseOrder::query()->whereIn('status', [PurchaseOrder::STATUS_ORDERED, PurchaseOrder::STATUS_PARTIAL])->count(),
                'open_value' => round((float) PurchaseOrder::query()->whereIn('status', [PurchaseOrder::STATUS_ORDERED, PurchaseOrder::STATUS_PARTIAL])->sum('total'), 2),
                'late' => PurchaseOrder::query()->whereIn('status', [PurchaseOrder::STATUS_ORDERED, PurchaseOrder::STATUS_PARTIAL])
                    ->whereNotNull('expected_date')->whereDate('expected_date', '<', today())->count(),
                'draft' => PurchaseOrder::query()->where('status', PurchaseOrder::STATUS_DRAFT)->count(),
            ],
            'statuses' => MaterialAdjustmentController::options(PurchaseOrder::STATUSES),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'code', 'name']),
            'warehouses' => Warehouse::options(),
        ]);
    }

    public function create(): View
    {
        return view('admin.purchase-orders.create', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        [$header, $lines] = $this->validated($request);
        $order = $this->purchasing->saveDraft(null, $header, $lines);

        if ($request->boolean('place')) {
            $this->purchasing->place($order);
        }

        return redirect()->route('admin.purchase-orders.show', $order)
            ->with('success', "PO {$order->code} tersimpan".($request->boolean('place') ? ' dan berstatus Dipesan.' : ' sebagai draft.'));
    }

    public function show(PurchaseOrder $purchaseOrder): View
    {
        $purchaseOrder->load([
            'supplier', 'user:id,name', 'warehouse:id,name',
            'items.material:id,code,name,unit', 'items.product:id,sku,name,unit',
            'receipts' => fn ($query) => $query->with(['user:id,name', 'warehouse:id,name', 'inbound:id,code,purchase_receipt_id', 'items'])->latest('id'),
            'bills' => fn ($query) => $query->latest('id'),
        ]);

        return view('admin.purchase-orders.show', [
            'order' => $purchaseOrder,
            'share' => PurchaseOrderShare::forPage($purchaseOrder),
            // Total berat & CBM barang jadi di PO; bahan baku tidak punya ukuran.
            'measure' => ($productLines = $purchaseOrder->items->whereNotNull('product_id'))->isEmpty()
                ? null
                : \App\Support\Measure::totalForIds($productLines->map(fn ($item) => [$item->product_id, $item->quantity])),
        ]);
    }

    /** PDF PO untuk dikirim ke pemasok (draf diberi tanda belum disetujui). */
    public function pdf(PurchaseOrder $purchaseOrder): Response
    {
        return PurchaseOrderShare::pdf($purchaseOrder)->download(PurchaseOrderShare::filename($purchaseOrder));
    }

    public function edit(PurchaseOrder $purchaseOrder): View|RedirectResponse
    {
        if (! $purchaseOrder->isDraft()) {
            return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('error', 'PO yang sudah dipesan tidak bisa diubah.');
        }

        return view('admin.purchase-orders.edit', $this->formData($purchaseOrder));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        [$header, $lines] = $this->validated($request);
        $this->purchasing->saveDraft($purchaseOrder, $header, $lines);

        if ($request->boolean('place')) {
            $this->purchasing->place($purchaseOrder);
        }

        return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('success', "PO {$purchaseOrder->code} diperbarui.");
    }

    public function destroy(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        if (! $purchaseOrder->isDraft()) {
            return back()->with('error', 'Hanya PO draft yang bisa dihapus. Batalkan PO yang sudah dipesan.');
        }

        $purchaseOrder->delete();

        return redirect()->route('admin.purchase-orders.index')->with('success', 'PO draft dihapus.');
    }

    public function place(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->purchasing->place($purchaseOrder);

        return back()->with('success', "PO {$purchaseOrder->code} berstatus Dipesan. Penerimaan barang bisa dicatat.");
    }

    public function cancel(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->purchasing->cancel($purchaseOrder);

        return back()->with('success', "PO {$purchaseOrder->code} dibatalkan.");
    }

    public function close(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->purchasing->close($purchaseOrder);

        return back()->with('success', "PO {$purchaseOrder->code} ditutup. Sisa yang belum datang tidak ditunggu lagi.");
    }

    public function receiveForm(PurchaseOrder $purchaseOrder): View|RedirectResponse
    {
        if (! $purchaseOrder->canReceive()) {
            return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('error', 'PO ini tidak sedang menunggu barang.');
        }

        $purchaseOrder->load(['supplier:id,code,name', 'items.material:id,code,name,unit', 'items.product:id,sku,name,unit']);

        return view('admin.purchase-orders.receive', ['order' => $purchaseOrder, 'warehouses' => Warehouse::options()]);
    }

    public function receive(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'delivery_note' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'warehouse_id' => Warehouse::rule(),
            'items' => ['required', 'array'],
            'items.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], ['items.required' => 'Isi jumlah yang diterima minimal untuk satu baris.'], ['date' => 'tanggal terima']);

        $receipt = $this->purchasing->receive($purchaseOrder, $data['date'], $data['delivery_note'] ?? null, $data['note'] ?? null, array_map('floatval', array_filter($data['items'], fn ($value) => $value !== null && $value !== '')), isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null);

        return redirect()->route('admin.purchase-orders.show', $purchaseOrder)
            ->with('success', "Penerimaan {$receipt->code} tercatat dan stok sudah bertambah.");
    }

    public function billForm(PurchaseOrder $purchaseOrder): View|RedirectResponse
    {
        $purchaseOrder->load(['supplier:id,code,name', 'items.material:id,code,name,unit', 'items.product:id,sku,name,unit']);

        if ($purchaseOrder->items->every(fn (PurchaseOrderItem $item) => $item->unbilledQuantity() <= 0)) {
            return redirect()->route('admin.purchase-orders.show', $purchaseOrder)->with('error', 'Belum ada barang diterima yang belum ditagih.');
        }

        return view('admin.purchase-orders.bill', ['order' => $purchaseOrder, 'code' => PurchaseBill::nextCode()]);
    }

    public function bill(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $data = $request->validate([
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:date'],
            'shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'tax' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array'],
            'items.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [], ['date' => 'tanggal tagihan', 'due_date' => 'jatuh tempo', 'invoice_number' => 'nomor faktur']);

        $bill = $this->purchasing->bill($purchaseOrder, [
            'invoice_number' => $data['invoice_number'] ?? null,
            'date' => $data['date'],
            'due_date' => $data['due_date'] ?? null,
            'shipping_cost' => (float) ($data['shipping_cost'] ?? 0),
            'tax' => (float) ($data['tax'] ?? 0),
            'discount' => (float) ($data['discount'] ?? 0),
            'note' => $data['note'] ?? null,
        ], array_map('floatval', array_filter($data['items'], fn ($value) => $value !== null && $value !== '')));

        return redirect()->route('admin.purchase-bills.show', $bill)->with('success', "Tagihan {$bill->code} tercatat.");
    }

    /** @return array<string, mixed> */
    protected function formData(?PurchaseOrder $order): array
    {
        $order?->load(['items.material:id,code,name,unit', 'items.product:id,sku,name,unit']);

        return [
            'order' => $order,
            'code' => $order?->code ?? PurchaseOrder::nextCode(),
            'suppliers' => Supplier::query()->where('is_active', true)->orWhere('id', $order?->supplier_id)->orderBy('name')->get(['id', 'code', 'name']),
            'materials' => ModuleAccess::active(ModuleAccess::MATERIALS)
                ? Material::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'cost'])
                : [],
            'products' => Product::query()->where('is_active', true)->where('type', Product::TYPE_SINGLE)->orderBy('name')
                ->get(['id', 'sku', 'name', 'unit', 'cost']),
            'materials_enabled' => ModuleAccess::active(ModuleAccess::MATERIALS),
            'warehouses' => Warehouse::options(),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    protected function validated(Request $request): array
    {
        $tenant = TenantContext::current()->require();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('tenant_id', $tenant)],
            'warehouse_id' => Warehouse::rule(),
            'date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.item_type' => ['required', Rule::in(ModuleAccess::active(ModuleAccess::MATERIALS) ? ['material', 'product'] : ['product'])],
            'items.*.material_id' => ['nullable', 'required_if:items.*.item_type,material', 'integer', Rule::exists('materials', 'id')->where('tenant_id', $tenant)],
            'items.*.product_id' => ['nullable', 'required_if:items.*.item_type,product', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ], [
            'items.required' => 'Tambahkan minimal satu barang.',
            'items.*.material_id.required_if' => 'Pilih bahan.',
            'items.*.product_id.required_if' => 'Pilih barang.',
            'items.*.quantity.gt' => 'Jumlah harus lebih dari nol.',
        ], ['supplier_id' => 'pemasok', 'warehouse_id' => 'gudang', 'date' => 'tanggal PO', 'expected_date' => 'perkiraan datang', 'items.*.quantity' => 'jumlah', 'items.*.unit_price' => 'harga']);

        $errors = [];
        foreach ($data['items'] as $index => $line) {
            if ($line['item_type'] === 'product' && floor((float) $line['quantity']) != (float) $line['quantity']) {
                $errors["items.{$index}.quantity"] = 'Jumlah barang jadi harus bilangan bulat.';
            }
        }
        $keys = collect($data['items'])->map(fn ($line) => $line['item_type'].':'.($line['item_type'] === 'material' ? $line['material_id'] : $line['product_id']));
        foreach ($keys->duplicates() as $index => $key) {
            $errors["items.{$index}.".($data['items'][$index]['item_type'] === 'material' ? 'material_id' : 'product_id')] = 'Barang yang sama sudah ada di baris lain.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            collect($data)->only(['supplier_id', 'warehouse_id', 'date', 'expected_date', 'reference', 'note'])->all(),
            array_values($data['items']),
        ];
    }
}
