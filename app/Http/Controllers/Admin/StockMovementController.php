<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\DateRange;
use App\Support\StockMovementSummary;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockMovementExportService;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Mutasi stok: seluruh pergerakan barang dari semua dokumen, dalam satu daftar.
 *
 * Halaman kartu stok per barang menjawab "apa yang terjadi pada barang ini".
 * Halaman ini menjawab "apa yang terjadi di gudang" — termasuk saat yang
 * dicari belum diketahui barangnya.
 */
class StockMovementController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:movements.view', only: ['index']),
            new Middleware('can:movements.export', only: ['export']),
        ];
    }

    public function index(Request $request): View
    {
        $movements = $this->filtered($request)
            ->with(['product', 'user', 'warehouse:id,name'])
            ->latest('created_at')
            ->latest('id')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'time' => fn ($query, $dir) => $query->orderBy('created_at', $dir)->orderBy('id', $dir),
                'product' => fn ($query, $dir) => $query->orderBy(
                    Product::select('name')->whereColumn('products.id', 'stock_movements.product_id'), $dir
                ),
                'type' => 'type',
                'quantity' => 'quantity',
                'balance' => 'balance_after',
            ], ['time', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.movements.index', [
            'movements' => $movements,
            'summary' => $this->summary($request),
            'sources' => StockMovement::SOURCES,
            'warehouses' => $warehouses = \App\Models\Warehouse::options(),
            'multiWarehouse' => $warehouses->count() > 1,
            // Dipakai dropdown pencarian barang; hanya yang pernah bergerak.
            'products' => Product::query()
                ->whereHas('movements')
                ->orderBy('name')
                ->get(['id', 'sku', 'name']),
        ] + ($this->nextExtras($request)));
    }

    /**
     * Data tambahan khusus tampilan Next.js: rentang yang benar-benar
     * berlaku (bawaannya hari ini) dan grafik masuk/keluar per hari.
     *
     * @return array<string, mixed>
     */
    protected function nextExtras(Request $request): array
    {
        $range = DateRange::fromRequest($request);
        $daily = [];

        if (! $range->isAll() && $range->from && $range->to) {
            $from = \Illuminate\Support\Carbon::parse($range->from);
            $to = \Illuminate\Support\Carbon::parse($range->to);

            // Grafik hanya untuk rentang yang masih terbaca per hari.
            if ($from->lte($to) && $from->diffInDays($to) < 92) {
                $rows = $this->filtered($request)->toBase()
                    ->selectRaw('DATE(created_at) as day')
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'in' THEN quantity ELSE 0 END), 0) as incoming")
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'out' THEN quantity ELSE 0 END), 0) as outgoing")
                    ->groupBy('day')
                    ->get()
                    ->keyBy('day');

                for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                    $key = $day->toDateString();
                    $daily[] = [
                        'day' => $key,
                        'incoming' => (int) ($rows[$key]->incoming ?? 0),
                        'outgoing' => (int) ($rows[$key]->outgoing ?? 0),
                    ];
                }
            }
        }

        return [
            'range' => ['from' => $range->from, 'to' => $range->to, 'all' => $range->isAll(), 'label' => $range->label()],
            'daily' => $daily,
        ];
    }

    /**
     * Unduh mutasi sesuai filter yang sedang aktif.
     */
    public function export(Request $request, StockMovementExportService $exporter): StreamedResponse
    {
        return $exporter->download(
            $this->filtered($request)->with(['product', 'user']),
            'mutasi-stok-'.now()->format('Y-m-d-Hi').'.xlsx',
        );
    }

    /**
     * Filter yang sama dipakai tabel di layar, ringkasannya, maupun berkas
     * hasil export — supaya ketiganya tidak pernah bercerita beda.
     */
    protected function filtered(Request $request): Builder
    {
        // Rentangnya lewat resolusi yang sama dengan daftar lain: bawaannya
        // hari berjalan, dan masukan yang tidak terbaca diabaikan alih-alih
        // menjatuhkan halaman.
        $range = DateRange::fromRequest($request);

        return StockMovement::query()
            ->search($request->string('search')->trim()->value())
            ->fromSource($request->string('source')->value())
            ->inBucket($request->string('bucket')->value())
            ->inWarehouse($request->input('warehouse'))
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->integer('product_id')))
            ->when(in_array($request->input('type'), ['in', 'out'], true), fn ($query) => $query->where('type', $request->input('type')))
            ->tap(fn ($query) => DateRange::constrain($query, 'created_at', $range->from, $range->to));
    }

    /**
     * Ringkasan periode yang sedang dilihat, dihitung dalam satu query.
     *
     * @return array<string, int>
     */
    protected function summary(Request $request): array
    {
        return StockMovementSummary::of($this->filtered($request));
    }
}
