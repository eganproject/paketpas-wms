<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Locations\LocationLedger;
use App\Models\PickBatch;
use App\Models\PickBatchItem;
use App\Models\PickBatchLine;
use App\Models\PickBatchOrder;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\Warehouse;
use App\Picking\BatchPicker;
use App\Services\OrderPlanner;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Picking gelombang (batch picking). Lihat docs/PICKING-GELOMBANG.md.
 *
 * Halaman daftar & detail, form buat gelombang dari resi siap kemas, dan dua
 * stasiun scan untuk HP: ambil (urut jalur rak) dan sortir (barang → slot).
 * Endpoint scan menjawab JSON berisi keadaan terbaru supaya layar berganti
 * seketika tanpa memuat ulang halaman.
 */
class PickBatchController extends Controller implements HasMiddleware
{
    public const DEADLINES = [
        '' => 'Semua batas kirim',
        'overdue' => 'Lewat batas',
        'today' => 'Batas sampai hari ini',
        'tomorrow' => 'Sampai besok',
        'week' => 'Sampai 7 hari',
        'priority' => 'Prioritas',
    ];

    /** Resi yang ditampilkan di form buat gelombang. */
    public const CANDIDATE_LIMIT = 300;

    public function __construct(protected BatchPicker $picker) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:pick-batches.view', only: ['index', 'show']),
            new Middleware('can:pick-batches.create', only: ['create', 'store', 'cancel']),
            new Middleware('can:pick-batches.pick', only: ['pick', 'sort', 'scanPick', 'short', 'resetItem', 'finishPicking', 'scanSort', 'finish']),
        ];
    }

    public function index(Request $request, OrderPlanner $planner): View
    {
        $planner->refresh();
        $warehouseId = $request->integer('warehouse') ?: null;

        $batches = PickBatch::query()
            ->with('warehouse:id,name', 'user:id,name', 'picker:id,name')
            ->withCount('orders')
            ->withCount(['orders as orders_sorted_count' => fn (Builder $q) => $q->whereNotNull('sorted_at')])
            ->withSum('items', 'quantity')
            ->withSum('items', 'picked_quantity')
            ->inWarehouse($warehouseId)
            ->when(array_key_exists((string) $request->input('status'), PickBatch::STATUSES), fn (Builder $q) => $q->where('status', $request->input('status')))
            ->when($request->input('status') === 'aktif', fn (Builder $q) => $q->active())
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('from') || $request->filled('to'), fn (Builder $q) => $q->dateBetween(DateRange::fromRequest($request)))
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'created' => fn ($q, $dir) => $q->orderBy('created_at', $dir)->orderBy('id', $dir),
                'code' => 'code',
            ], ['created', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $counts = PickBatch::query()->inWarehouse($warehouseId)->toBase()
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('admin.pick-batches.index', [
            'batches' => $batches,
            'statuses' => PickBatch::STATUSES,
            'counts' => [
                'picking' => (int) ($counts[PickBatch::STATUS_PICKING] ?? 0),
                'sorting' => (int) ($counts[PickBatch::STATUS_SORTING] ?? 0),
            ],
            'warehouses' => Warehouse::options(),
            'ready_orders' => $this->picker->candidates($warehouseId ?: Warehouse::defaultId())->count(),
        ]);
    }

    public function create(Request $request, OrderPlanner $planner): View
    {
        $planner->refresh();
        $warehouseId = $request->integer('warehouse') ?: Warehouse::defaultId();
        $search = $request->string('search')->trim()->value();

        $base = $this->picker->candidates($warehouseId);
        $filtered = (clone $base)
            ->deadline($request->input('deadline'))
            ->when($request->filled('marketplace'), fn (Builder $q) => $q->where('shipment_orders.marketplace', $request->input('marketplace')))
            ->when($request->filled('courier'), fn (Builder $q) => $q->where('shipment_orders.courier', $request->input('courier')))
            ->when($search, fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereLike('shipment_orders.tracking_number', "%{$search}%")
                ->orWhereLike('shipment_orders.order_number', "%{$search}%")
                ->orWhereHas('items', fn (Builder $i) => $i->whereLike('sku', "%{$search}%"))));

        $orders = (clone $filtered)
            ->with('items:id,shipment_order_id,sku,quantity')
            ->mostUrgentFirst()
            ->limit(self::CANDIDATE_LIMIT)
            ->get(['shipment_orders.id', 'tracking_number', 'order_number', 'marketplace', 'store_name', 'courier', 'shipping_method', 'ship_by', 'is_priority', 'paid_at', 'order_date', 'created_at']);

        return view('admin.pick-batches.create', [
            'warehouses' => Warehouse::options(),
            'warehouse_id' => $warehouseId,
            'max_orders' => BatchPicker::maxOrders(),
            'total' => (clone $filtered)->count(),
            'ready_total' => (clone $base)->count(),
            'limit' => self::CANDIDATE_LIMIT,
            'deadlines' => self::DEADLINES,
            'marketplaces' => (clone $base)->whereNotNull('shipment_orders.marketplace')->distinct()->orderBy('shipment_orders.marketplace')->pluck('shipment_orders.marketplace')->values(),
            'couriers' => (clone $base)->whereNotNull('shipment_orders.courier')->distinct()->orderBy('shipment_orders.courier')->pluck('shipment_orders.courier')->values(),
            'orders' => $orders->map(fn (ShipmentOrder $order) => [
                'id' => $order->id,
                'tracking_number' => $order->tracking_number,
                'order_number' => $order->order_number,
                'marketplace' => $order->marketplace,
                'store_name' => $order->store_name,
                'courier' => $order->courier,
                'ship_by' => $order->ship_by?->toIso8601String(),
                'is_priority' => (bool) $order->is_priority,
                'units' => (int) $order->items->sum('quantity'),
                'skus' => $order->items->pluck('sku')->unique()->count(),
                'summary' => $order->items->take(3)->map(fn ($item) => "{$item->sku} ×{$item->quantity}")->implode(', ')
                    .($order->items->count() > 3 ? ', …' : ''),
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', TenantRule::exists('warehouses')],
            'orders' => ['required', 'array', 'min:1'],
            'orders.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['orders' => 'pesanan', 'warehouse_id' => 'gudang']);

        app(OrderPlanner::class)->refresh();
        $batch = $this->picker->create((int) $data['warehouse_id'], $data['orders'], $data['note'] ?? null, $request->user());

        return redirect()
            ->route('admin.pick-batches.pick', $batch)
            ->with('success', "Gelombang {$batch->code} dibuat ({$batch->orders()->count()} pesanan). Mulai ambil barang.");
    }

    public function show(PickBatch $pickBatch): View
    {
        return view('admin.pick-batches.show', $this->payload($pickBatch));
    }

    /** Stasiun ambil (HP): urut jalur rak, scan lokasi + barang. */
    public function pick(PickBatch $pickBatch): View|RedirectResponse
    {
        if (! $pickBatch->isPicking()) {
            return redirect()->route($pickBatch->isSorting() ? 'admin.pick-batches.sort' : 'admin.pick-batches.show', $pickBatch);
        }

        return view('admin.pick-batches.pick', $this->payload($pickBatch));
    }

    /** Stasiun sortir (HP/meja): scan barang, sistem menyebut slot pesanannya. */
    public function sort(PickBatch $pickBatch): View|RedirectResponse
    {
        if (! $pickBatch->isSorting()) {
            return redirect()->route($pickBatch->isPicking() ? 'admin.pick-batches.pick' : 'admin.pick-batches.show', $pickBatch);
        }

        return view('admin.pick-batches.sort', $this->payload($pickBatch));
    }

    public function scanPick(Request $request, PickBatch $pickBatch): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:191'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:99999'],
            'location_id' => ['nullable', 'integer'],
        ]);

        $result = $this->picker->scanPick(
            $pickBatch,
            $data['code'],
            (int) ($data['quantity'] ?? 1),
            isset($data['location_id']) ? (int) $data['location_id'] : null,
            $request->user(),
        );

        return response()->json($result + ['state' => $this->payload($pickBatch->refresh())]);
    }

    public function short(Request $request, PickBatch $pickBatch, PickBatchItem $item): JsonResponse
    {
        abort_unless((int) $item->pick_batch_id === (int) $pickBatch->id, 404);

        $data = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:99999']], [], ['quantity' => 'jumlah kurang']);
        $message = $this->picker->markShort($pickBatch, $item, (int) $data['quantity']);

        return response()->json(['message' => $message, 'state' => $this->payload($pickBatch->refresh())]);
    }

    public function resetItem(PickBatch $pickBatch, PickBatchItem $item): JsonResponse
    {
        abort_unless((int) $item->pick_batch_id === (int) $pickBatch->id, 404);

        $this->picker->resetItem($pickBatch, $item);

        return response()->json(['message' => 'Baris diulang dari nol.', 'state' => $this->payload($pickBatch->refresh())]);
    }

    public function finishPicking(PickBatch $pickBatch): RedirectResponse
    {
        $this->picker->finishPicking($pickBatch);

        return redirect()->route('admin.pick-batches.sort', $pickBatch)
            ->with('success', 'Tahap ambil selesai. Sortir barang ke slot pesanan.');
    }

    public function scanSort(Request $request, PickBatch $pickBatch): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:191'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:99999'],
        ]);

        $result = $this->picker->scanSort($pickBatch, $data['code'], (int) ($data['quantity'] ?? 1), $request->user());

        return response()->json($result + ['state' => $this->payload($pickBatch->refresh())]);
    }

    public function finish(PickBatch $pickBatch): RedirectResponse
    {
        $this->picker->finish($pickBatch);

        return redirect()->route('admin.pick-batches.show', $pickBatch)
            ->with('success', "Gelombang {$pickBatch->code} selesai. Pesanan yang lengkap tersortir tinggal discan di QC Kemas.");
    }

    public function cancel(PickBatch $pickBatch): RedirectResponse
    {
        $this->picker->cancel($pickBatch);

        return redirect()->route('admin.pick-batches.show', $pickBatch)
            ->with('success', "Gelombang {$pickBatch->code} dibatalkan. Kembalikan barang yang sudah diambil ke raknya.");
    }

    /**
     * Keadaan lengkap satu gelombang, dipakai detail dan kedua stasiun.
     *
     * @return array<string, mixed>
     */
    /**
     * Saran batch ambil (modul Batch & Kedaluwarsa) per barang untuk seluruh
     * kebutuhan gelombang, sama seperti kolom "Batch Ambil" di packing list.
     *
     * @return array<int, string>
     */
    protected function lotLabels(PickBatch $batch, \Illuminate\Support\Collection $items): array
    {
        $lots = app(\App\Lots\LotLedger::class);

        if (! $batch->isActive() || ! $lots->enabled()) {
            return [];
        }

        $needs = $items->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();

        return collect($lots->suggest((int) $batch->warehouse_id, $needs))
            ->map(fn (array $suggestion) => \App\Lots\LotLedger::describe($suggestion))
            ->filter()
            ->all();
    }

    protected function payload(PickBatch $batch): array
    {
        $batch->load('warehouse:id,name,code', 'user:id,name', 'picker:id,name', 'sorter:id,name');

        $items = $batch->items()
            ->with(['product' => fn ($q) => $q->select(['id', 'sku', 'name', 'unit', 'barcode', 'image_path', 'product_group_id', 'option1'])
                ->with('group:id,image_path,options')])
            ->orderBy('sequence')
            ->get();

        $orders = $batch->orders()
            ->with([
                'shipmentOrder' => fn ($q) => $q->select(['id', 'tracking_number', 'order_number', 'marketplace', 'store_name', 'courier', 'buyer_name', 'cancelled_at', 'ship_by', 'is_priority'])
                    ->with('outbound'),
                'lines',
            ])
            ->orderBy('slot')
            ->get();

        $productIds = $orders->flatMap(fn (PickBatchOrder $o) => $o->lines->pluck('product_id'))->unique()->values();
        $products = Product::query()->whereKey($productIds->all())->get(['id', 'sku', 'name', 'unit'])->keyBy('id');
        $leftovers = $this->picker->leftovers($batch);
        $leftoverProducts = Product::query()->whereKey($leftovers->pluck('product_id')->all())->get(['id', 'sku', 'name', 'unit'])->keyBy('id');
        $lotLabels = $this->lotLabels($batch, $items);

        return [
            'batch' => $batch,
            'items' => $items->map(fn (PickBatchItem $item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku,
                'name' => $item->product?->name,
                'unit' => $item->product?->unit,
                'barcode' => $item->product?->barcode,
                'image_url' => $item->product?->image_url,
                'location_id' => $item->location_id,
                'location_code' => $item->location_code,
                'lot_label' => $lotLabels[$item->product_id] ?? null,
                'sequence' => $item->sequence,
                'quantity' => $item->quantity,
                'picked_quantity' => $item->picked_quantity,
                'short_quantity' => $item->short_quantity,
                'remaining' => $item->remaining(),
            ])->values(),
            'orders' => $orders->map(function (PickBatchOrder $order) use ($products) {
                $shipment = $order->shipmentOrder;

                return [
                    'id' => $order->id,
                    'slot' => $order->slot,
                    'sorted' => $order->isSorted(),
                    'sorted_at' => $order->sorted_at?->toIso8601String(),
                    'shipment_order_id' => $order->shipment_order_id,
                    'tracking_number' => $shipment?->tracking_number,
                    'order_number' => $shipment?->order_number,
                    'marketplace' => $shipment?->marketplace,
                    'store_name' => $shipment?->store_name,
                    'courier' => $shipment?->courier,
                    'buyer_name' => $shipment?->buyer_name,
                    'ship_by' => $shipment?->ship_by?->toIso8601String(),
                    'is_priority' => (bool) $shipment?->is_priority,
                    'cancelled' => (bool) $shipment?->isCancelled(),
                    'shipped' => (bool) $shipment?->outbound?->isPosted(),
                    'outbound_id' => $shipment?->outbound?->id,
                    'units' => (int) $order->lines->sum('quantity'),
                    'sorted_units' => (int) $order->lines->sum('sorted_quantity'),
                    'lines' => $order->lines->map(fn (PickBatchLine $line) => [
                        'product_id' => $line->product_id,
                        'sku' => $products->get($line->product_id)?->sku,
                        'name' => $products->get($line->product_id)?->name,
                        'unit' => $products->get($line->product_id)?->unit,
                        'quantity' => $line->quantity,
                        'sorted_quantity' => $line->sorted_quantity,
                    ])->values(),
                ];
            })->values(),
            'progress' => $this->picker->progress($batch),
            'leftovers' => $leftovers->map(fn (array $row) => $row + [
                'sku' => $leftoverProducts->get($row['product_id'])?->sku,
                'name' => $leftoverProducts->get($row['product_id'])?->name,
                'unit' => $leftoverProducts->get($row['product_id'])?->unit,
            ])->values(),
            'settings' => [
                'require_location_scan' => $this->picker->requiresLocationScan(),
                'locations_enabled' => app(LocationLedger::class)->enabled(),
                'allow_quantity' => (bool) module_setting('orders.scan_allow_quantity'),
            ],
        ];
    }
}
