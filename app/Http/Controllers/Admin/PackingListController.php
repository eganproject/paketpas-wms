<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Services\OrderPlanner;
use App\Services\TableExport;
use App\Support\DateRange;
use App\Support\PackingList;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Packing list: total barang yang harus dikemas dari pesanan yang masuk,
 * dan sisanya yang belum lolos QC Kemas.
 *
 * Halaman ini hanya membaca. Resi yang sudah dikirim atau dibatalkan tidak
 * dihitung — barangnya tidak lagi perlu dikemas.
 */
class PackingListController extends Controller implements HasMiddleware
{
    /** Jenis packing list. */
    public const DAILY = 'harian';

    public const ALL = 'semua';

    public const BY_UPLOAD = 'unggahan';

    public const TYPES = [
        self::DAILY => 'Harian (resi siap)',
        self::ALL => 'Keseluruhan (belum diproses)',
        self::BY_UPLOAD => 'Per tanggal masuk',
    ];

    /** Batas kirim pada packing list harian. */
    public const DUE = [
        '' => 'Semua yang siap',
        'today' => 'Batas sampai hari ini',
        'tomorrow' => 'Sampai besok',
        'week' => 'Sampai 7 hari',
    ];

    /** Banyaknya resi yang ditampilkan di layar; Excel memuat semuanya. */

    public const SHOW = [
        '' => 'Semua barang',
        'sisa' => 'Masih ada sisa',
        'selesai' => 'Sudah lengkap',
    ];

    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.view'),
        ];
    }

    public function index(Request $request, OrderPlanner $planner): View
    {
        $planner->refresh();
        $data = $this->build($request);

        // Dua tabel di satu halaman, jadi masing-masing punya parameter
        // halaman, urutan, dan jumlah barisnya sendiri (sku_*, resi_*).
        $data['skuRows'] = Listing::collection($data['rows'], $request, [
            'sku' => 'sku',
            'orders' => 'orders',
            'ordered' => 'ordered',
            'scanned' => 'scanned',
            'remaining' => 'remaining',
            'progress' => fn (array $row) => $row['ordered'] > 0 ? $row['scanned'] / $row['ordered'] : 0,
            // Urut jalur ambil: lokasi pertama yang disarankan; tanpa lokasi di akhir.
            'location' => fn (array $row) => ($row['pick_first'] ?? null) === null ? "\u{FFFF}" : $row['pick_first'],
        ], perPage: 50, pageName: 'sku');

        $data['resi'] = $data['type'] === self::BY_UPLOAD ? collect() : $this->resiQuery($request, $data)
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'resi' => 'shipment_orders.tracking_number',
                'deadline' => 'shipment_orders.ship_by',
                'order_date' => 'shipment_orders.order_date',
            ], pageName: 'resi'))
            ->paginate(Listing::perPage($request, 50, 'resi'), ['*'], 'resi')
            ->withQueryString();

        $distinct = fn (string $column) => ShipmentOrder::filterOptions($column);

        return view('admin.orders.packing', array_merge($data, [
            'marketplaces' => $distinct('marketplace'),
            'stores' => $distinct('store_name'),
            'couriers' => $distinct('courier'),
            'warehouses' => $warehouses = \App\Models\Warehouse::options(),
            'multiWarehouse' => $warehouses->count() > 1,
        ]));
    }

    /**
     * Excel dengan saringan dan mode ringkasan yang sama dengan layar.
     * Lembar kedua memuat resi yang belum tuntas per barang.
     */
    public function excel(Request $request, OrderPlanner $planner): StreamedResponse
    {
        $planner->refresh();

        ['rows' => $rows, 'list' => $list, 'mode' => $mode] = $data = $this->build($request);
        $bySku = $mode === PackingList::BY_SKU;

        $export = TableExport::make('Packing List');

        foreach ($this->describe($request, $data) as $line) {
            $export->note($line);
        }

        $export->note(sprintf(
            '%s resi · %s unit harus dikemas · %s sudah QC · %s sisa',
            $list->totals['orders'], $list->totals['ordered'], $list->totals['scanned'], $list->totals['remaining'],
        ));

        $export->sheet('Packing List', [
            ['No', 'number'],
            ['SKU', 'text'],
            ['Nama Barang', 'text'],
            ['Keterangan', 'text'],
            ['Jumlah Resi', 'number'],
            ['Total Qty', 'sum'],
            ['Sudah QC', 'sum'],
            ['Sisa', 'sum'],
            ['Resi Belum Tuntas', 'number'],
            // Modul Lokasi Rak: kolom terakhir supaya susunan kolom lama tetap.
            ...($data['pick_warehouse'] && app(\App\Locations\LocationLedger::class)->enabled() ? [['Lokasi Ambil', 'text']] : []),
            ...($data['pick_warehouse'] && app(\App\Lots\LotLedger::class)->enabled() ? [['Batch Ambil', 'text']] : []),
        ], $rows->values()->map(fn (array $row, int $index) => [
            $index + 1,
            $row['sku'],
            $row['name'],
            $this->remark($row, $bySku),
            $row['orders'],
            $row['ordered'],
            $row['scanned'],
            $row['remaining'],
            $row['open_orders'],
            ...($data['pick_warehouse'] && app(\App\Locations\LocationLedger::class)->enabled() ? [$row['pick_label'] ?? ''] : []),
            ...($data['pick_warehouse'] && app(\App\Lots\LotLedger::class)->enabled() ? [$row['lot_label'] ?? ''] : []),
        ]));

        if ($data['type'] !== self::BY_UPLOAD) {
            $export->sheet('Daftar Resi', [
                ['No', 'number'],
                ['No. Resi', 'text'],
                ['No. Pesanan', 'text'],
                ['Batas Kirim', 'datetime'],
                ['Keterangan Batas', 'text'],
                ['Prioritas', 'text'],
                ['Jenis', 'text'],
                ['Tanggal Pesanan', 'datetime'],
                ['Kurir', 'text'],
                ['Isi Pesanan', 'text'],
                ['Kesiapan Stok', 'text'],
            ], (function () use ($request, $data) {
                $number = 0;

                foreach ($this->resiQuery($request, $data)->lazy(500) as $order) {
                    yield $this->resiRow(++$number, $order);
                }
            })());
        }

        $export->sheet('Resi Belum Tuntas', [
            ['SKU', 'text'],
            ['Nama Barang', 'text'],
            ['No. Resi', 'text'],
        ], (function () use ($rows) {
            foreach ($rows as $row) {
                foreach ($row['open_resi'] as $resi) {
                    yield [$row['sku'], $row['name'], $resi];
                }

                if ($row['open_orders'] > count($row['open_resi'])) {
                    yield [$row['sku'], $row['name'], '… dan '.($row['open_orders'] - count($row['open_resi'])).' resi lainnya'];
                }
            }
        })());

        return $export->download($this->filename($request, 'xlsx'));
    }

    /**
     * PDF untuk dicetak dan dibawa packer: daftar barang dengan kotak centang.
     */
    public function pdf(Request $request, OrderPlanner $planner): Response
    {
        $planner->refresh();
        $data = $this->build($request);

        // Daftar resi (label yang diambil dari rak) hanya untuk packing list
        // harian; daftar keseluruhan bisa berisi puluhan ribu resi.
        $resi = $data['type'] === self::DAILY ? $this->resiQuery($request, $data)->limit(2000)->get() : collect();

        $pdf = Pdf::loadView('pdf.packing-list', array_merge($data, [
            'resi' => $resi,
            'filters' => $this->describe($request, $data),
            'images' => $request->boolean('gambar', true) ? $this->thumbnails($data['rows']) : [],
        ]))->setPaper('a4', 'portrait');

        return $pdf->download($this->filename($request, 'pdf'));
    }

    /**
     * Daftar dan saringan yang sama untuk layar, Excel, dan PDF.
     *
     * @return array<string, mixed>
     */
    protected function build(Request $request): array
    {
        $type = $this->type($request);
        $due = array_key_exists((string) $request->input('batas'), self::DUE) ? (string) $request->input('batas') : '';

        $mode = $request->input('per') === PackingList::BY_PRODUCT ? PackingList::BY_PRODUCT : PackingList::BY_SKU;
        $list = PackingList::for($this->filtered($request, $type, $due), $mode);

        $show = array_key_exists((string) $request->input('show'), self::SHOW) ? (string) $request->input('show') : '';
        $search = trim((string) $request->input('search'));

        $rows = $list->rows
            ->when($show === 'sisa', fn ($rows) => $rows->where('remaining', '>', 0))
            ->when($show === 'selesai', fn ($rows) => $rows->where('remaining', 0))
            ->when($search !== '', fn ($rows) => $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['sku'].' '.$row['name']), mb_strtolower($search))))
            ->values();

        [$rows, $pickWarehouse] = $this->withPickLocations($request, $rows);

        return [
            'pick_warehouse' => $pickWarehouse,
            'list' => $list,
            'rows' => $rows,
            'show' => $show,
            'mode' => $mode,
            'type' => $type,
            'due' => $due,
        ];
    }

    /**
     * Modul Lokasi Rak: saran lokasi ambil untuk sisa yang belum dikemas,
     * dengan urutan yang sama dengan pemotongan stok lokasi saat terkirim.
     * Hanya bila gudangnya jelas (disaring, atau hanya satu gudang).
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $rows
     * @return array{0: \Illuminate\Support\Collection<int, array<string, mixed>>, 1: int|null}
     */
    protected function withPickLocations(Request $request, $rows): array
    {
        $ledger = app(\App\Locations\LocationLedger::class);
        $lots = app(\App\Lots\LotLedger::class);
        $locationsOn = $ledger->enabled();
        $lotsOn = $lots->enabled();

        if (! $locationsOn && ! $lotsOn) {
            return [$rows, null];
        }

        $warehouseId = $request->integer('warehouse') ?: (\App\Models\Warehouse::isMulti() ? null : \App\Models\Warehouse::defaultId());

        if (! $warehouseId) {
            return [$rows->map(fn (array $row) => $row + ['pick' => null, 'pick_label' => null, 'pick_first' => null, 'lot_pick' => null, 'lot_label' => null]), null];
        }

        $singles = Product::query()->singles()->whereKey($rows->pluck('product_id')->filter()->unique()->all())->pluck('id')->flip();
        $needs = $rows->filter(fn (array $row) => $row['product_id'] && isset($singles[$row['product_id']]) && $row['remaining'] > 0)
            ->groupBy('product_id')
            ->map(fn ($group) => (int) $group->sum('remaining'))
            ->all();
        $suggestions = $locationsOn ? $ledger->suggest($warehouseId, $needs) : [];
        // Modul Batch & Kedaluwarsa: batch yang diambil menurut FIFO/FEFO/LIFO.
        $lotSuggestions = $lotsOn ? $lots->suggest($warehouseId, $needs) : [];

        return [$rows->map(function (array $row) use ($suggestions, $lotSuggestions) {
            $pick = $row['product_id'] ? ($suggestions[$row['product_id']] ?? null) : null;
            $lot = $row['product_id'] ? ($lotSuggestions[$row['product_id']] ?? null) : null;

            return $row + [
                'pick' => $pick,
                'pick_label' => \App\Locations\LocationLedger::describe($pick) ?: null,
                'pick_first' => $pick['locations'][0]['code'] ?? null,
                'lot_pick' => $lot,
                'lot_label' => \App\Lots\LotLedger::describe($lot) ?: null,
            ];
        }), $warehouseId];
    }

    /**
     * Harian bila tidak dipilih; "per tanggal masuk" bila halaman dibuka
     * dengan rentang tanggal (tautan dari Pesanan).
     */
    protected function type(Request $request): string
    {
        $type = (string) $request->input('jenis');

        if (array_key_exists($type, self::TYPES)) {
            return $type;
        }

        return $request->hasAny(['from', 'to', 'range']) ? self::BY_UPLOAD : self::DAILY;
    }

    /**
     * Resi pada packing list, paling mendesak lebih dulu.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resiQuery(Request $request, array $data): Builder
    {
        return $this->filtered($request, $data['type'], $data['due'])
            ->with([
                'items:id,shipment_order_id,sku,quantity,product_id',
                // Gambar barang untuk kolom Isi; varian tanpa gambar memakai gambar induknya.
                'items.product:id,sku,name,image_path,product_group_id,option1',
                'items.product.group:id,image_path,options',
            ])
            ->mostUrgentFirst();
    }

    /**
     * @return array<int, mixed>
     */
    protected function resiRow(int $number, ShipmentOrder $order): array
    {
        return [
            $number,
            $order->tracking_number,
            $order->order_number,
            $order->ship_by,
            $order->deadlineState()[0] ?? 'Belum ada batas',
            $order->is_priority ? 'Ya' : '',
            OrderController::orderKind($order),
            $order->order_date,
            $order->courier,
            $order->items->map(fn ($item) => $item->sku.' x'.$item->quantity)->implode(', '),
            match ($order->stock_status) {
                OrderPlanner::READY => 'Siap dikemas',
                OrderPlanner::WAITING => 'Menunggu stok'.($order->stock_note ? ' ('.$order->stock_note.')' : ''),
                OrderPlanner::UNKNOWN_SKU => 'SKU tidak dikenal',
                default => '',
            },
        ];
    }

    /**
     * Saringan yang berlaku, dalam kalimat pendek untuk kepala berkas.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    protected function describe(Request $request, array $data): array
    {
        $parts = ['Jenis: '.self::TYPES[$data['type']]];

        if ($data['type'] === self::DAILY) {
            $parts[] = self::DUE[$data['due']].', urut batas kirim (prioritas lebih dulu)';
        } elseif ($data['type'] === self::ALL) {
            $parts[] = 'Semua resi yang belum mulai discan di QC Kemas, tanpa melihat stok';
        } else {
            $parts[] = 'Tanggal masuk: '.DateRange::fromRequest($request)->label();
        }

        foreach (['marketplace' => 'Marketplace', 'store' => 'Toko', 'courier' => 'Kurir'] as $key => $label) {
            if ($request->filled($key)) {
                $parts[] = $label.': '.$request->string($key);
            }
        }

        $parts[] = 'Ringkas per: '.($data['mode'] === PackingList::BY_PRODUCT ? 'barang di rak (paket dipecah)' : 'SKU di resi');

        if ($data['show'] !== '') {
            $parts[] = 'Tampilkan: '.mb_strtolower(self::SHOW[$data['show']]);
        }

        if ($request->filled('search')) {
            $parts[] = 'Cari: '.trim((string) $request->input('search'));
        }

        return [implode(' · ', $parts)];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function remark(array $row, bool $bySku): string
    {
        return collect([
            $row['matched'] ? null : 'SKU belum terdaftar',
            $row['from_bundle'] ? ($bySku ? 'Paket bundling' : 'Termasuk isi paket') : null,
        ])->filter()->implode(', ');
    }

    protected function filename(Request $request, string $extension): string
    {
        $mode = $request->input('per') === PackingList::BY_PRODUCT ? '-per-barang' : '';
        $type = '-'.$this->type($request);

        return 'packing-list'.$type.$mode.'-'.now()->format('Y-m-d-Hi').'.'.$extension;
    }

    /**
     * Gambar kecil tiap barang sebagai data URI, supaya PDF tidak perlu
     * membaca berkas asli yang bisa berukuran besar. Hasil kecilnya disimpan,
     * sehingga cetakan berikutnya cepat.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $rows
     * @return array<string, string> image_path => data URI
     */
    protected function thumbnails($rows): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [];
        }

        $disk = Storage::disk(Product::IMAGE_DISK);
        $images = [];

        foreach ($rows->pluck('image_path')->filter()->unique() as $path) {
            try {
                if (! $disk->exists($path)) {
                    continue;
                }

                $cache = 'pdf-thumbs/'.md5($path.'|'.$disk->lastModified($path)).'.jpg';

                if (! Storage::disk('local')->exists($cache)) {
                    $source = @imagecreatefromstring($disk->get($path));

                    if (! $source) {
                        continue;
                    }

                    $size = 120;
                    $width = imagesx($source);
                    $height = imagesy($source);
                    $side = min($width, $height);
                    $thumb = imagecreatetruecolor($size, $size);
                    imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
                    imagecopyresampled($thumb, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);

                    ob_start();
                    imagejpeg($thumb, null, 80);
                    Storage::disk('local')->put($cache, (string) ob_get_clean());
                    imagedestroy($thumb);
                    imagedestroy($source);
                }

                $images[$path] = 'data:image/jpeg;base64,'.base64_encode(Storage::disk('local')->get($cache));
            } catch (\Throwable) {
                // Gambar yang rusak tidak boleh menggagalkan cetakan.
                continue;
            }
        }

        return $images;
    }

    /**
     * Resi yang dihitung.
     */
    protected function filtered(Request $request, string $type = self::BY_UPLOAD, string $due = ''): Builder
    {
        return ShipmentOrder::query()
            ->when($type === self::DAILY, fn (Builder $query) => $query
                ->stockStatus(OrderPlanner::READY)
                ->when($due !== '', fn (Builder $query) => $query->deadline($due)))
            ->when($type === self::ALL, fn (Builder $query) => $query->notStarted())
            ->when($type === self::BY_UPLOAD, fn (Builder $query) => $query->dateBetween(DateRange::fromRequest($request)))
            ->when($request->filled('marketplace'), fn (Builder $query) => $query->where('marketplace', $request->string('marketplace')))
            ->when($request->filled('store'), fn (Builder $query) => $query->where('store_name', $request->string('store')))
            ->when($request->filled('courier'), fn (Builder $query) => $query->where('courier', $request->string('courier')))
            // Daftar ambil barang per gudang pengirim.
            ->inWarehouse($request->input('warehouse'));
    }
}
