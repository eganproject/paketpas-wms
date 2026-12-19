<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Locations\LocationLedger;
use App\Models\LocationMovement;
use App\Models\LocationStock;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Services\TableExport;
use App\Support\Barcode128;
use App\Support\CartonLabelLayout;
use App\Support\Listing;
use App\Support\QrCode;
use App\Tenancy\TenantRule;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Master lokasi rak per gudang, isi tiap lokasi, kartu stok lokasi, dan
 * label QR lokasi. Lihat docs/LOKASI-RAK.md.
 */
class LocationController extends Controller implements HasMiddleware
{
    /** Batas label sekali cetak. */
    public const MAX_LABELS = 500;

    /** Batas lokasi sekali buat massal. */
    public const MAX_BULK = 1000;

    public static function middleware(): array
    {
        return [
            new Middleware('can:locations.view', only: ['index', 'show', 'lookup', 'export']),
            new Middleware('can:locations.manage', only: ['store', 'update', 'destroy', 'bulk', 'labels']),
        ];
    }

    public function index(Request $request): View
    {
        $placed = LocationStock::query()->toBase()
            ->selectRaw('location_id, SUM(stock) as units, SUM(damaged_stock) as damaged, SUM(CASE WHEN stock > 0 OR damaged_stock > 0 THEN 1 ELSE 0 END) as skus')
            ->groupBy('location_id');

        $locations = $this->filtered($request)
            ->leftJoinSub($placed, 'p', 'p.location_id', '=', 'warehouse_locations.id')
            ->select('warehouse_locations.*')
            ->selectRaw('COALESCE(p.units, 0) as units, COALESCE(p.damaged, 0) as damaged_units, COALESCE(p.skus, 0) as sku_count')
            ->with('warehouse:id,code,name')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => fn ($q, $dir) => $q->orderBy('warehouse_locations.code', $dir),
                'zone' => fn ($q, $dir) => $q->orderBy('warehouse_locations.zone', $dir)->orderBy('warehouse_locations.code'),
                'sequence' => fn ($q, $dir) => $q->orderBy('warehouse_locations.pick_sequence', $dir)->orderBy('warehouse_locations.code'),
                'units' => fn ($q, $dir) => $q->orderByRaw('COALESCE(p.units, 0) '.($dir === 'asc' ? 'asc' : 'desc')),
                'skus' => fn ($q, $dir) => $q->orderByRaw('COALESCE(p.skus, 0) '.($dir === 'asc' ? 'asc' : 'desc')),
            ], ['sequence', 'asc']))
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        // Kapasitas rak terisi, satu kueri untuk satu halaman.
        $usage = app(\App\Locations\LocationCapacity::class)->usage($locations->getCollection()->pluck('id')->all());

        $locations->getCollection()->each(function (WarehouseLocation $location) use ($usage) {
            $location->units = (int) $location->units;
            $location->damaged_units = (int) $location->damaged_units;
            $location->sku_count = (int) $location->sku_count;
            $location->setAttribute('capacity', \App\Locations\LocationCapacity::describe($location, $usage[$location->id] ?? null));
        });

        $warehouseId = $request->integer('warehouse') ?: null;
        $unplaced = app(LocationLedger::class)->unplacedQuery($warehouseId)->get();
        $all = WarehouseLocation::query()->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId));
        $filled = LocationStock::query()
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->where(fn ($q) => $q->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0))
            ->distinct()
            ->count('location_id');

        return view('admin.locations.index', [
            'locations' => $locations,
            'warehouses' => Warehouse::options(),
            'zones' => WarehouseLocation::query()->whereNotNull('zone')->distinct()->orderBy('zone')->pluck('zone'),
            'types' => WarehouseLocation::TYPES,
            'stats' => [
                'locations' => (clone $all)->count(),
                'active' => (clone $all)->where('is_active', true)->count(),
                'filled' => $filled,
                'unplaced_units' => (int) $unplaced->sum(fn ($row) => max(0, (int) $row->unplaced)),
                'unplaced_skus' => $unplaced->filter(fn ($row) => (int) $row->unplaced > 0)->count(),
                // Rak berbatas kapasitas yang sudah >= 90% terisi.
                'nearly_full' => $this->nearlyFull(clone $all),
            ],
            'layouts' => collect(CartonLabelLayout::forLocations())->map(fn ($layout, $key) => ['key' => $key, 'label' => $layout['label'], 'hint' => $layout['hint']])->values(),
        ]);
    }

    /** Jumlah rak berbatas kapasitas yang hampir/sudah penuh. */
    protected function nearlyFull($query): int
    {
        $limited = $query->where(fn ($q) => $q->where('max_cbm', '>', 0)->orWhere('max_weight_kg', '>', 0))
            ->limit(5000)
            ->get(['id', 'max_cbm', 'max_weight_kg']);

        if ($limited->isEmpty()) {
            return 0;
        }

        $usage = app(\App\Locations\LocationCapacity::class)->usage($limited->pluck('id')->all());

        return $limited->filter(function (WarehouseLocation $location) use ($usage) {
            $used = $usage[$location->id] ?? null;

            return $used && (\App\Locations\LocationCapacity::percent($location, $used['cbm'], $used['weight_kg']) ?? 0) >= \App\Locations\LocationCapacity::NEARLY_FULL;
        })->count();
    }

    /** Isi satu lokasi dan riwayat keluar-masuknya. */
    public function show(Request $request, WarehouseLocation $location): View
    {
        $location->load('warehouse:id,code,name');
        $search = $request->string('search')->trim()->value();

        $contents = LocationStock::query()
            ->where('location_stocks.location_id', $location->id)
            ->where(fn ($q) => $q->where('location_stocks.stock', '>', 0)->orWhere('location_stocks.damaged_stock', '>', 0))
            ->when($search, fn ($q) => $q->whereHas('product', fn ($p) => $p->search($search)))
            ->with('product:id,sku,name,unit,image_path,product_group_id', 'product.group:id,image_path')
            ->join('products', 'products.id', '=', 'location_stocks.product_id')
            ->orderBy('products.name')
            ->select('location_stocks.*')
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        $movements = LocationMovement::query()
            ->where('location_id', $location->id)
            ->with('product:id,sku,name,unit', 'user:id,name', 'reference')
            ->latest('id')
            ->limit(50)
            ->get();

        return view('admin.locations.show', [
            'location' => $location,
            'capacity' => \App\Locations\LocationCapacity::describe(
                $location,
                app(\App\Locations\LocationCapacity::class)->usage([$location->id])[$location->id] ?? null,
            ),
            'contents' => $contents,
            'movements' => $movements,
            'totals' => [
                'units' => (int) LocationStock::query()->where('location_id', $location->id)->sum('stock'),
                'damaged' => (int) LocationStock::query()->where('location_id', $location->id)->sum('damaged_stock'),
                'skus' => LocationStock::query()->where('location_id', $location->id)
                    ->where(fn ($q) => $q->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0))->count(),
            ],
            'types' => WarehouseLocation::TYPES,
            'warehouses' => Warehouse::options(),
        ]);
    }

    /**
     * Cari lokasi lewat scan/ketik kode, dipakai form putaway & pindah lokasi.
     * Isi QR label lokasi adalah kodenya.
     */
    public function lookup(Request $request): View
    {
        $request->validate(['code' => ['required', 'string', 'max:200'], 'warehouse' => ['nullable', 'integer']]);

        $code = WarehouseLocation::normalizeCode(Str::afterLast($request->string('code')->value(), '/'));
        $location = WarehouseLocation::query()
            ->where('code', $code)
            ->when($request->integer('warehouse'), fn ($q, $id) => $q->where('warehouse_id', $id))
            ->orderByDesc('is_active')
            ->first(['id', 'warehouse_id', 'code', 'zone', 'name', 'type', 'is_active']);

        if (! $location) {
            throw ValidationException::withMessages(['code' => "Lokasi {$code} tidak ditemukan di gudang ini."]);
        }

        return view('admin.locations.lookup', [
            'location' => $location,
            'contents' => LocationStock::query()->where('location_id', $location->id)->where('stock', '>', 0)
                ->with('product:id,sku,name,unit')->get(['id', 'product_id', 'stock', 'damaged_stock']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $location = WarehouseLocation::create($data);

        return back()->with('success', "Lokasi {$location->code} ditambahkan.");
    }

    public function update(Request $request, WarehouseLocation $location): RedirectResponse
    {
        $data = $this->validated($request, $location);

        if ((int) $data['warehouse_id'] !== (int) $location->warehouse_id && $this->hasStock($location)) {
            return back()->with('error', "Lokasi {$location->code} masih berisi barang, jadi gudangnya tidak bisa diganti. Pindahkan isinya dulu.");
        }

        $location->update($data);

        return back()->with('success', "Lokasi {$location->code} diperbarui.");
    }

    /** Hapus lokasi yang belum pernah dipakai; yang pernah dipakai dinonaktifkan saja. */
    public function destroy(WarehouseLocation $location): RedirectResponse
    {
        if ($this->hasStock($location)) {
            return back()->with('error', "Lokasi {$location->code} masih berisi barang. Pindahkan isinya dulu, atau nonaktifkan lokasinya.");
        }

        if (LocationMovement::query()->where('location_id', $location->id)->exists()
            || \App\Models\LocationMoveItem::query()->where(fn ($q) => $q->where('from_location_id', $location->id)->orWhere('to_location_id', $location->id))->exists()) {
            $location->update(['is_active' => false]);

            return redirect()->route('admin.locations.index')->with('success', "Lokasi {$location->code} punya riwayat, jadi dinonaktifkan (tidak dihapus).");
        }

        LocationStock::query()->where('location_id', $location->id)->delete();
        $location->delete();

        return redirect()->route('admin.locations.index')->with('success', "Lokasi {$location->code} dihapus.");
    }

    /**
     * Buat banyak lokasi sekaligus dari pola: awalan (zona) + rak + tingkat
     * (+ bin), mis. A-01-01 s/d A-10-04. Kode yang sudah ada dilewati.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'warehouse_id' => Warehouse::rule(),
            'prefix' => ['nullable', 'string', 'max:20'],
            'zone' => ['nullable', 'string', 'max:50'],
            'type' => ['nullable', Rule::in(array_keys(WarehouseLocation::TYPES))],
            'separator' => ['nullable', 'string', 'max:1', Rule::in(['-', '.', '/', ''])],
            'rack_from' => ['required', 'integer', 'min:0', 'max:999'],
            'rack_to' => ['required', 'integer', 'min:0', 'max:999', 'gte:rack_from'],
            'level_from' => ['nullable', 'integer', 'min:0', 'max:99'],
            'level_to' => ['nullable', 'integer', 'min:0', 'max:99', 'gte:level_from', 'required_with:level_from'],
            'bin_from' => ['nullable', 'integer', 'min:0', 'max:99'],
            'bin_to' => ['nullable', 'integer', 'min:0', 'max:99', 'gte:bin_from', 'required_with:bin_from'],
            'pad' => ['nullable', 'integer', 'min:1', 'max:3'],
        ], [], [
            'prefix' => 'awalan', 'rack_from' => 'rak dari', 'rack_to' => 'rak sampai',
            'level_from' => 'tingkat dari', 'level_to' => 'tingkat sampai', 'bin_from' => 'bin dari', 'bin_to' => 'bin sampai',
        ]);

        $warehouseId = (int) ($data['warehouse_id'] ?? 0) ?: Warehouse::defaultId();
        $sep = $data['separator'] ?? '-';
        $pad = (int) ($data['pad'] ?? 2);
        $prefix = WarehouseLocation::normalizeCode($data['prefix'] ?? '');
        $num = fn (int $n) => str_pad((string) $n, $pad, '0', STR_PAD_LEFT);

        $levels = isset($data['level_from']) ? range((int) $data['level_from'], (int) $data['level_to']) : [null];
        $bins = isset($data['bin_from']) ? range((int) $data['bin_from'], (int) $data['bin_to']) : [null];
        $racks = range((int) $data['rack_from'], (int) $data['rack_to']);

        if (count($racks) * count($levels) * count($bins) > self::MAX_BULK) {
            throw ValidationException::withMessages(['rack_to' => 'Maksimal '.self::MAX_BULK.' lokasi sekali buat. Perkecil rentangnya.']);
        }

        $codes = [];
        $sequence = (int) WarehouseLocation::query()->where('warehouse_id', $warehouseId)->max('pick_sequence');

        foreach ($racks as $rack) {
            foreach ($levels as $level) {
                foreach ($bins as $bin) {
                    $parts = array_filter([$prefix ?: null, $num($rack), $level === null ? null : $num($level), $bin === null ? null : $num($bin)], fn ($p) => $p !== null);
                    $codes[] = WarehouseLocation::normalizeCode(implode($sep, $parts));
                }
            }
        }

        $existing = WarehouseLocation::query()->where('warehouse_id', $warehouseId)->whereIn('code', $codes)->pluck('code')->all();
        $new = array_values(array_diff(array_unique($codes), $existing));

        foreach ($new as $code) {
            WarehouseLocation::create([
                'warehouse_id' => $warehouseId,
                'code' => $code,
                'zone' => $data['zone'] ?? ($prefix ?: null),
                'type' => $data['type'] ?? WarehouseLocation::TYPE_STORAGE,
                'pick_sequence' => ++$sequence,
            ]);
        }

        $skipped = count($codes) - count($new);

        return back()->with('success', count($new).' lokasi dibuat'.($skipped > 0 ? ", {$skipped} sudah ada dan dilewati" : '').'.');
    }

    /** PDF label QR lokasi (isi QR = kode lokasi). Pilih lewat ids[] atau scope=filtered. */
    public function labels(Request $request): Response
    {
        $request->validate([
            'ids' => ['nullable', 'array'], 'ids.*' => ['integer'], 'layout' => ['nullable', 'string'],
            'code' => ['nullable', 'in:qr,barcode'],
        ]);
        // Barcode garis (Code 128) untuk scanner laser yang tidak bisa membaca QR.
        $barcode = $request->input('code') === 'barcode';

        $query = match (true) {
            $request->filled('ids') => WarehouseLocation::query()->whereIn('id', collect((array) $request->input('ids'))->map(fn ($id) => (int) $id)->all()),
            $request->input('scope') === 'filtered' => $this->filtered($request),
            default => null,
        };

        if (! $query) {
            throw ValidationException::withMessages(['ids' => 'Pilih lokasi yang labelnya mau dicetak.']);
        }

        $total = (clone $query)->count();

        if ($total === 0 || $total > self::MAX_LABELS) {
            throw ValidationException::withMessages(['ids' => $total === 0
                ? 'Tidak ada lokasi untuk dicetak.'
                : 'Maksimal '.self::MAX_LABELS.' label sekali cetak; yang diminta '.number_format($total, 0, ',', '.').'.']);
        }

        $layout = CartonLabelLayout::get($request->input('layout'), locations: true);
        $labels = $query->with('warehouse:id,code,name')
            ->orderBy('warehouse_locations.pick_sequence')->orderBy('warehouse_locations.code')
            ->get(['warehouse_locations.*'])
            ->map(fn (WarehouseLocation $location) => [
                'code' => $location->code,
                // Kode beraksen tidak bisa jadi Code 128: label itu tetap QR.
                'qr' => $barcode && Barcode128::supports($location->code) ? null : QrCode::file($location->code),
                'barcode' => $barcode && Barcode128::supports($location->code) ? Barcode128::file($location->code) : null,
                'zone' => $location->zone,
                'name' => Str::limit((string) $location->name, $layout['name_chars'], '…'),
                'type' => $location->typeLabel(),
                'warehouse' => Warehouse::isMulti() ? $location->warehouse?->name : null,
            ])->all();

        @set_time_limit(120);

        return Pdf::loadView('pdf.location-labels', [
            'pages' => array_chunk($labels, $layout['per_page']),
            'layout' => $layout,
            'barcode' => $barcode,
        ])
            ->setPaper(CartonLabelLayout::paper($layout))
            ->setOption('isFontSubsettingEnabled', true)
            ->stream('label-lokasi-'.now()->format('Ymd-His').'.pdf');
    }

    /** Excel isi lokasi (satu baris per barang per lokasi), dengan saringan daftar. */
    public function export(Request $request): StreamedResponse
    {
        $ids = $this->filtered($request)->pluck('warehouse_locations.id');

        $rows = (function () use ($ids) {
            $number = 0;

            foreach ($ids->chunk(500) as $chunk) {
                $stocks = LocationStock::query()
                    ->whereIn('location_id', $chunk->all())
                    ->where(fn ($q) => $q->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0))
                    ->with('location:id,code,zone,warehouse_id', 'location.warehouse:id,name', 'product:id,sku,name,unit')
                    ->get()
                    ->sortBy(fn ($row) => [$row->location?->code, $row->product?->name]);

                foreach ($stocks as $row) {
                    yield [
                        ++$number,
                        $row->location?->warehouse?->name,
                        $row->location?->code,
                        $row->location?->zone,
                        $row->product?->sku,
                        $row->product?->name,
                        $row->stock,
                        $row->damaged_stock,
                        $row->product?->unit,
                    ];
                }
            }
        })();

        return TableExport::make('Isi Lokasi Rak')
            ->note('Dicetak '.now()->format('d/m/Y H:i'))
            ->sheet('Isi Lokasi', [
                ['No', 'number'],
                ['Gudang', 'text'],
                ['Lokasi', 'text'],
                ['Zona', 'text'],
                ['SKU', 'text'],
                ['Nama Barang', 'text'],
                ['Layak Jual', 'sum'],
                ['Karantina', 'sum'],
                ['Satuan', 'text'],
            ], $rows)
            ->download('isi-lokasi-rak-'.now()->format('Y-m-d-Hi').'.xlsx');
    }

    protected function filtered(Request $request): Builder
    {
        $fill = (string) $request->input('fill');
        $hasStock = fn ($q) => $q->select('location_id')->from('location_stocks')
            ->where(fn ($w) => $w->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0));

        return WarehouseLocation::query()
            ->when($request->integer('warehouse'), fn ($q, $id) => $q->where('warehouse_locations.warehouse_id', $id))
            ->when($request->filled('zone'), fn ($q) => $q->where('warehouse_locations.zone', $request->string('zone')->value()))
            ->when($request->filled('type'), fn ($q) => $q->where('warehouse_locations.type', $request->string('type')->value()))
            ->when($request->input('status') === 'active', fn ($q) => $q->where('warehouse_locations.is_active', true))
            ->when($request->input('status') === 'inactive', fn ($q) => $q->where('warehouse_locations.is_active', false))
            ->when($fill === 'filled', fn ($q) => $q->whereIn('warehouse_locations.id', $hasStock))
            ->when($fill === 'empty', fn ($q) => $q->whereNotIn('warehouse_locations.id', $hasStock))
            ->when($request->filled('product'), fn ($q) => $q->whereIn('warehouse_locations.id', LocationStock::query()->select('location_id')
                ->where('stock', '>', 0)
                ->whereHas('product', fn ($p) => $p->search($request->string('product')->trim()->value()))))
            ->search($request->string('search')->trim()->value());
    }

    protected function hasStock(WarehouseLocation $location): bool
    {
        return LocationStock::query()->where('location_id', $location->id)
            ->where(fn ($q) => $q->where('stock', '>', 0)->orWhere('damaged_stock', '>', 0))
            ->exists();
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?WarehouseLocation $location = null): array
    {
        $request->merge(['code' => WarehouseLocation::normalizeCode($request->input('code'))]);

        if (! $request->filled('warehouse_id')) {
            $request->merge(['warehouse_id' => $location?->warehouse_id ?? Warehouse::defaultId()]);
        }

        $data = $request->validate([
            'warehouse_id' => Warehouse::rule(true),
            'code' => ['required', 'string', 'max:50',
                TenantRule::unique('warehouse_locations', 'code')->where('warehouse_id', (int) $request->input('warehouse_id'))->ignore($location)],
            'zone' => ['nullable', 'string', 'max:50'],
            'name' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(WarehouseLocation::TYPES))],
            'pick_sequence' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
            // Kapasitas rak (docs/BERAT-DIMENSI.md). Kosong = tanpa batas.
            'max_cbm' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'max_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ], [], ['code' => 'kode lokasi', 'zone' => 'zona', 'name' => 'keterangan', 'pick_sequence' => 'urutan jalur', 'max_cbm' => 'kapasitas CBM', 'max_weight_kg' => 'kapasitas berat']);

        $data['zone'] = filled($data['zone'] ?? null) ? WarehouseLocation::normalizeCode($data['zone']) : null;
        $data['type'] ??= WarehouseLocation::TYPE_STORAGE;
        $data['pick_sequence'] = (int) ($data['pick_sequence'] ?? 0);

        foreach (['max_cbm', 'max_weight_kg'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = (float) $data[$field] > 0 ? (float) $data[$field] : null;
            }
        }

        return $data;
    }
}
