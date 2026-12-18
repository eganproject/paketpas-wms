<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Lots\LotLedger;
use App\Models\StockLot;
use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Services\TableExport;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Daftar batch & tanggal kedaluwarsa, peringatan mendekati kedaluwarsa,
 * kartu stok batch, dan ubah kode/tanggal batch.
 * Lihat docs/BATCH-KEDALUWARSA.md.
 */
class LotController extends Controller implements HasMiddleware
{
    public const STATUSES = ['expired', 'near', 'ok', 'none'];

    public static function middleware(): array
    {
        return [
            new Middleware('can:lots.view', only: ['index', 'show', 'export']),
            new Middleware('can:lots.manage', only: ['update']),
        ];
    }

    public function index(Request $request): View
    {
        $near = LotLedger::nearExpiryDays();

        $lots = $this->filtered($request)
            ->with('warehouse:id,code,name', 'product:id,sku,name,unit,image_path,product_group_id', 'product.group:id,image_path')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                // Tanpa tanggal kedaluwarsa paling akhir.
                'expiry' => fn ($q, $dir) => $q->orderByRaw('CASE WHEN stock_lots.expiry_date IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('stock_lots.expiry_date', $dir)->orderBy('stock_lots.id'),
                'received' => fn ($q, $dir) => $q->orderBy('stock_lots.received_at', $dir)->orderBy('stock_lots.id', $dir),
                'code' => fn ($q, $dir) => $q->orderBy('stock_lots.lot_code', $dir),
                'stock' => fn ($q, $dir) => $q->orderBy('stock_lots.stock', $dir),
            ], ['expiry', 'asc']))
            ->paginate(Listing::perPage($request, 50))
            ->withQueryString();

        $warehouseId = $request->integer('warehouse') ?: null;
        $base = StockLot::query()->withStock()->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId));
        $today = Carbon::today()->toDateString();
        $limit = Carbon::today()->addDays($near)->toDateString();

        return view('admin.lots.index', [
            'lots' => $lots,
            'warehouses' => Warehouse::options(),
            'method' => LotLedger::method(),
            'method_label' => LotLedger::METHODS[LotLedger::method()],
            'costing' => LotLedger::costing(),
            'near_days' => $near,
            'stats' => [
                'lots' => (clone $base)->count(),
                'expired_lots' => (clone $base)->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $today)->count(),
                'expired_units' => (int) (clone $base)->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $today)->sum('stock'),
                'near_lots' => (clone $base)->whereDate('expiry_date', '>', $today)->whereDate('expiry_date', '<=', $limit)->count(),
                'near_units' => (int) (clone $base)->whereDate('expiry_date', '>', $today)->whereDate('expiry_date', '<=', $limit)->sum('stock'),
            ],
        ]);
    }

    /** Satu batch dan riwayat keluar-masuknya. */
    public function show(StockLot $lot): View
    {
        $lot->load('warehouse:id,code,name', 'product:id,sku,name,unit', 'source');

        return view('admin.lots.show', [
            'lot' => $lot,
            'source_code' => $lot->source?->getAttribute('code'),
            'source_url' => $lot->source ? \App\Models\LocationMovement::referenceUrl($lot->source) : null,
            'movements' => StockLotMovement::query()
                ->where('lot_id', $lot->id)
                ->with('user:id,name', 'reference')
                ->latest('id')
                ->limit(100)
                ->get(),
        ]);
    }

    public function update(Request $request, StockLot $lot, LotLedger $ledger): RedirectResponse
    {
        $data = $request->validate([
            'lot_code' => ['required', 'string', 'max:60'],
            'expiry_date' => ['nullable', 'date'],
        ], [], ['lot_code' => 'kode batch', 'expiry_date' => 'tanggal kedaluwarsa']);

        $ledger->rename($lot, $data['lot_code'], $data['expiry_date'] ?? null);

        return back()->with('success', "Batch {$lot->lot_code} diperbarui.");
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request)
            ->with('warehouse:id,name', 'product:id,sku,name,unit')
            ->orderByRaw('CASE WHEN stock_lots.expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('stock_lots.expiry_date')
            ->orderBy('stock_lots.id');

        $rows = (function () use ($query) {
            $number = 0;

            foreach ($query->lazy(500) as $lot) {
                yield [
                    ++$number,
                    $lot->warehouse?->name,
                    $lot->product?->sku,
                    $lot->product?->name,
                    $lot->lot_code,
                    $lot->expiry_date?->format('d/m/Y'),
                    $lot->expiry_status_label,
                    $lot->received_at?->format('d/m/Y'),
                    $lot->stock,
                    $lot->damaged_stock,
                    $lot->product?->unit,
                ];
            }
        })();

        return TableExport::make('Batch & Kedaluwarsa')
            ->note('Metode keluar '.strtoupper(LotLedger::method()).' · dicetak '.now()->format('d/m/Y H:i'))
            ->sheet('Batch', [
                ['No', 'number'],
                ['Gudang', 'text'],
                ['SKU', 'text'],
                ['Nama Barang', 'text'],
                ['Batch', 'text'],
                ['Kedaluwarsa', 'text'],
                ['Status', 'text'],
                ['Tanggal Masuk', 'text'],
                ['Layak Jual', 'sum'],
                ['Karantina', 'sum'],
                ['Satuan', 'text'],
            ], $rows)
            ->download('batch-kedaluwarsa-'.now()->format('Ymd-His').'.xlsx');
    }

    /** @return Builder<StockLot> */
    protected function filtered(Request $request): Builder
    {
        $request->validate([
            'status' => ['nullable', Rule::in([...self::STATUSES, 'all', 'empty'])],
            'warehouse' => ['nullable', 'integer'],
            'product' => ['nullable', 'integer'],
        ]);

        $today = Carbon::today()->toDateString();
        $limit = Carbon::today()->addDays(LotLedger::nearExpiryDays())->toDateString();
        $search = $request->string('search')->trim()->value();
        $status = $request->input('status');

        return StockLot::query()
            ->select('stock_lots.*')
            // Bawaan: batch yang masih ada isinya. "empty" = batch habis (riwayat).
            ->when($status === 'empty', fn ($q) => $q->where('stock', 0)->where('damaged_stock', 0), fn ($q) => $q->when($status !== 'all', fn ($q) => $q->withStock()))
            ->when($request->integer('warehouse'), fn ($q, $id) => $q->where('stock_lots.warehouse_id', $id))
            ->when($request->integer('product'), fn ($q, $id) => $q->where('stock_lots.product_id', $id))
            ->when($status === 'expired', fn ($q) => $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $today))
            ->when($status === 'near', fn ($q) => $q->whereDate('expiry_date', '>', $today)->whereDate('expiry_date', '<=', $limit))
            ->when($status === 'ok', fn ($q) => $q->whereDate('expiry_date', '>', $limit))
            ->when($status === 'none', fn ($q) => $q->whereNull('expiry_date'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('stock_lots.lot_code', 'like', '%'.mb_strtoupper($search).'%')
                ->orWhereHas('product', fn ($p) => $p->search($search))));
    }
}
