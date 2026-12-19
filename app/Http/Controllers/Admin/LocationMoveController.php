<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Locations\LocationLedger;
use App\Models\LocationMove;
use App\Models\LocationStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Models\WarehouseStock;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Putaway (barang belum ditempatkan → rak) dan pindah barang antar rak di
 * satu gudang. Lihat docs/LOKASI-RAK.md.
 */
class LocationMoveController extends Controller implements HasMiddleware
{
    public const TAB_QUEUE = 'antrean';

    public const TAB_HISTORY = 'riwayat';

    public static function middleware(): array
    {
        return [
            new Middleware('can:location-moves.view', only: ['index', 'show', 'stock']),
            new Middleware('can:location-moves.create', only: ['create', 'store']),
        ];
    }

    public function index(Request $request, LocationLedger $ledger): View
    {
        $tab = $request->input('tab') === self::TAB_HISTORY ? self::TAB_HISTORY : self::TAB_QUEUE;
        $warehouseId = $request->integer('warehouse') ?: null;
        $search = $request->string('search')->trim()->value();

        $queueQuery = $ledger->unplacedQuery($warehouseId)
            ->join('products', 'products.id', '=', 'warehouse_stocks.product_id')
            ->where('products.type', Product::TYPE_SINGLE)
            ->when($search, fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('products.name', "%{$search}%")
                ->orWhereLike('products.sku', "%{$search}%")
                ->orWhereLike('products.barcode', "%{$search}%")));

        $data = [
            'tab' => $tab,
            'warehouses' => Warehouse::options(),
            'locations' => WarehouseLocation::options(),
            'queue_count' => (clone $queueQuery)->count(),
            'queue' => null,
            'moves' => null,
        ];

        if ($tab === self::TAB_QUEUE) {
            $queue = $queueQuery
                ->addSelect('products.sku', 'products.name', 'products.unit', 'products.location as product_location')
                ->tap(fn ($query) => Listing::sort($query, $request, [
                    'product' => 'products.name',
                    'unplaced' => fn ($q, $dir) => $q->orderByRaw('warehouse_stocks.stock - COALESCE(p.placed, 0) '.($dir === 'asc' ? 'asc' : 'desc')),
                ], ['unplaced', 'desc']))
                ->paginate(Listing::perPage($request, 50))
                ->withQueryString();

            // Saran lokasi simpan per baris, dengan dua kueri untuk satu halaman.
            $rows = collect($queue->items());
            $existing = LocationStock::query()
                ->join('warehouse_locations as l', 'l.id', '=', 'location_stocks.location_id')
                ->whereIn('location_stocks.product_id', $rows->pluck('product_id')->unique()->all())
                ->where('location_stocks.stock', '>', 0)
                ->where('l.is_active', true)
                ->orderByDesc('location_stocks.stock')
                ->toBase()
                ->get(['location_stocks.product_id', 'location_stocks.warehouse_id', 'l.id', 'l.code']);
            $byCode = WarehouseLocation::query()->active()
                ->whereIn('code', $rows->pluck('product_location')->filter()->map(fn ($c) => WarehouseLocation::normalizeCode($c))->unique()->all())
                ->get(['id', 'warehouse_id', 'code']);

            // Kapasitas rak: saran yang sudah penuh diganti rak lain yang muat.
            $limited = WarehouseLocation::query()
                ->whereKey($existing->pluck('id')->merge($byCode->pluck('id'))->unique()->all())
                ->where(fn ($q) => $q->where('max_cbm', '>', 0)->orWhere('max_weight_kg', '>', 0))
                ->get()
                ->keyBy('id');
            $queueProducts = $limited->isEmpty() ? collect() : Product::query()->whereKey($rows->pluck('product_id')->unique()->all())->get()->keyBy('id');

            $queue->setCollection($rows->map(function ($row) use ($existing, $byCode, $limited, $queueProducts, $ledger) {
                $suggestion = $existing->first(fn ($e) => (int) $e->product_id === (int) $row->product_id && (int) $e->warehouse_id === (int) $row->warehouse_id)
                    ?? $byCode->first(fn ($l) => (int) $l->warehouse_id === (int) $row->warehouse_id && $l->code === WarehouseLocation::normalizeCode($row->product_location));

                if ($suggestion && $limited->has((int) $suggestion->id) && ($product = $queueProducts->get((int) $row->product_id))) {
                    $suggestion = $ledger->roomFor($limited->get((int) $suggestion->id), $product, (int) $row->warehouse_id, max(1, (int) $row->unplaced));
                }

                return [
                    'key' => $row->warehouse_id.'-'.$row->product_id,
                    'warehouse_id' => (int) $row->warehouse_id,
                    'product_id' => (int) $row->product_id,
                    'sku' => $row->sku,
                    'name' => $row->name,
                    'unit' => $row->unit,
                    'unplaced' => max(0, (int) $row->unplaced),
                    'unplaced_damaged' => max(0, (int) $row->unplaced_damaged),
                    'suggested_location_id' => $suggestion ? (int) $suggestion->id : null,
                    'suggested_location_code' => $suggestion?->code,
                ];
            }));

            $data['queue'] = $queue;
        } else {
            $data['moves'] = LocationMove::query()
                ->with('warehouse:id,name', 'user:id,name')
                ->withCount('items')
                ->withSum('items', 'quantity')
                ->inWarehouse($warehouseId)
                ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->value()))
                ->search($search)
                ->dateBetween(DateRange::fromRequest($request))
                ->tap(fn ($query) => Listing::sort($query, $request, [
                    'date' => fn ($q, $dir) => $q->orderBy('date', $dir)->orderBy('id', $dir),
                    'code' => 'code',
                ], ['date', 'desc']))
                ->paginate(Listing::perPage($request))
                ->withQueryString();
        }

        return view('admin.location-moves.index', $data);
    }

    /**
     * Form putaway/pindah lokasi. ?warehouse=&products[]= mengisi baris dari
     * antrean putaway (jumlah = yang belum ditempatkan, tujuan = saran).
     */
    public function create(Request $request, LocationLedger $ledger): View
    {
        $warehouseId = $request->integer('warehouse') ?: Warehouse::defaultId();
        $lines = [];
        $ids = collect((array) $request->input('products'))->map(fn ($id) => (int) $id)->filter()->unique()->take(200);

        if ($ids->isNotEmpty()) {
            $unplaced = $ledger->unplacedQuery($warehouseId)->whereIn('warehouse_stocks.product_id', $ids->all())->get()->keyBy('product_id');

            foreach (Product::query()->whereKey($ids->all())->get() as $product) {
                $row = $unplaced->get($product->id);
                $quantity = max(0, (int) ($row->unplaced ?? 0));

                if ($quantity === 0) {
                    continue;
                }

                $lines[] = [
                    'product_id' => $product->id,
                    'from_location_id' => null,
                    'to_location_id' => $ledger->putawaySuggestion($product, $warehouseId, $quantity)?->id,
                    'bucket' => StockMovement::BUCKET_GOOD,
                    'quantity' => $quantity,
                ];
            }
        }

        return view('admin.location-moves.create', [
            'code' => LocationMove::nextCode(),
            'warehouse_id' => $warehouseId,
            'warehouses' => Warehouse::options(),
            'locations' => WarehouseLocation::options(),
            'products' => Product::singles()->where('is_active', true)->orderBy('name')->get(['id', 'sku', 'barcode', 'name', 'unit', 'product_group_id', 'image_path']),
            'lines' => $lines,
        ]);
    }

    /**
     * Saldo satu barang per lokasi di satu gudang (untuk form): yang belum
     * ditempatkan, isi tiap lokasi, dan saran lokasi simpan.
     */
    public function stock(Request $request, LocationLedger $ledger): View
    {
        $request->validate(['product' => ['required', 'integer'], 'warehouse' => ['nullable', 'integer']]);

        $product = Product::query()->findOrFail($request->integer('product'));
        $warehouseId = $request->integer('warehouse') ?: Warehouse::defaultId();
        $breakdown = WarehouseStock::breakdown([$product->id]);
        $balance = $breakdown[$product->id][$warehouseId] ?? ['stock' => 0, 'damaged_stock' => 0];
        $rows = $ledger->forProducts($warehouseId, [$product->id])->get($product->id, collect());

        return view('admin.location-moves.stock', [
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'stock' => (int) $balance['stock'],
            'damaged_stock' => (int) $balance['damaged_stock'],
            'unplaced' => max(0, (int) $balance['stock'] - (int) $rows->sum('stock')),
            'unplaced_damaged' => max(0, (int) $balance['damaged_stock'] - (int) $rows->sum('damaged_stock')),
            'locations' => $rows->map(fn ($row) => [
                'id' => (int) $row->location_id,
                'code' => $row->code,
                'stock' => (int) $row->stock,
                'damaged_stock' => (int) $row->damaged_stock,
            ])->values(),
            'suggested_location_id' => $ledger->putawaySuggestion($product, $warehouseId, max(1, (int) $balance['stock'] - (int) $rows->sum('stock')))?->id,
        ]);
    }

    public function store(Request $request, LocationLedger $ledger): RedirectResponse
    {
        $request->merge(['items' => collect($request->input('items', []))
            ->filter(fn ($line) => is_array($line) && filled($line['product_id'] ?? null))
            ->map(fn (array $line) => array_merge($line, [
                'from_location_id' => filled($line['from_location_id'] ?? null) ? $line['from_location_id'] : null,
                'to_location_id' => filled($line['to_location_id'] ?? null) ? $line['to_location_id'] : null,
                'bucket' => ($line['bucket'] ?? null) === StockMovement::BUCKET_DAMAGED ? StockMovement::BUCKET_DAMAGED : StockMovement::BUCKET_GOOD,
            ]))
            ->values()
            ->all()]);

        $data = $request->validate([
            'warehouse_id' => Warehouse::rule(),
            'date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')],
            'items.*.from_location_id' => ['nullable', 'integer', TenantRule::exists('warehouse_locations')],
            'items.*.to_location_id' => ['nullable', 'integer', TenantRule::exists('warehouse_locations'), 'different:items.*.from_location_id'],
            'items.*.bucket' => ['required', Rule::in([StockMovement::BUCKET_GOOD, StockMovement::BUCKET_DAMAGED])],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ], [
            'items.required' => 'Tambahkan minimal satu baris barang.',
        ], [
            'items.*.to_location_id' => 'lokasi tujuan',
            'items.*.from_location_id' => 'lokasi asal',
            'items.*.quantity' => 'jumlah',
        ]);

        foreach ($data['items'] as $index => $line) {
            if (empty($line['from_location_id']) && empty($line['to_location_id'])) {
                throw ValidationException::withMessages(["items.{$index}.to_location_id" => 'Pilih lokasi tujuan.']);
            }
        }

        $warehouseId = (int) ($data['warehouse_id'] ?? 0) ?: Warehouse::defaultId();
        $putaway = collect($data['items'])->every(fn ($line) => empty($line['from_location_id']));

        // Kapasitas rak (docs/BERAT-DIMENSI.md): tolak atau beri peringatan.
        $capacity = app(\App\Locations\LocationCapacity::class);
        $overflows = $capacity->overflows($data['items']);

        if ($overflows !== [] && $capacity->mode() === 'block') {
            throw ValidationException::withMessages(collect($overflows)->mapWithKeys(fn ($o) => [
                "items.{$o['index']}.to_location_id" => "Rak {$o['code']} akan terisi {$o['percent']}% dari kapasitasnya. Pilih rak lain atau kurangi jumlahnya.",
            ])->all());
        }

        $move = DB::transaction(function () use ($data, $warehouseId, $putaway, $ledger) {
            $move = LocationMove::create([
                'code' => LocationMove::nextCode(),
                'date' => $data['date'] ?? now()->toDateString(),
                'warehouse_id' => $warehouseId,
                'kind' => $putaway ? LocationMove::KIND_PUTAWAY : LocationMove::KIND_MOVE,
                'note' => $data['note'] ?? null,
                'user_id' => auth()->id(),
            ]);

            $move->items()->createMany(collect($data['items'])->map(fn ($line) => [
                'product_id' => (int) $line['product_id'],
                'from_location_id' => $line['from_location_id'] ? (int) $line['from_location_id'] : null,
                'to_location_id' => $line['to_location_id'] ? (int) $line['to_location_id'] : null,
                'bucket' => $line['bucket'],
                'quantity' => (int) $line['quantity'],
            ])->all());

            $ledger->relocate($move);

            return $move;
        });

        $message = ($putaway ? 'Putaway ' : 'Pindah lokasi ')."{$move->code} selesai, ".count($data['items']).' baris.';

        if ($overflows !== []) {
            $codes = collect($overflows)->map(fn ($o) => "{$o['code']} ({$o['percent']}%)")->unique()->implode(', ');
            $message .= " Perhatian: rak {$codes} melebihi kapasitas.";
        }

        // Putaway cepat dari antrean tetap di halaman antrean.
        if ($request->boolean('stay')) {
            return back()->with('success', $message);
        }

        return redirect()->route('admin.location-moves.show', $move)->with('success', $message);
    }

    public function show(LocationMove $locationMove): View
    {
        $locationMove->load([
            'warehouse:id,name', 'user:id,name',
            'items.product:id,sku,name,unit',
            'items.fromLocation:id,code', 'items.toLocation:id,code',
        ]);

        return view('admin.location-moves.show', ['move' => $locationMove]);
    }
}
