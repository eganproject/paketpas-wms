<?php

namespace App\Http\Controllers\Admin;

use App\Models\Warehouse;
use App\Http\Controllers\Controller;
use App\Support\DateRange;
use App\Http\Requests\Admin\StoreStockAdjustmentRequest;
use App\Http\Requests\Admin\UpdateStockAdjustmentRequest;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Services\ApprovalService;
use App\Services\TableExport;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockAdjustmentController extends Controller implements HasMiddleware
{
    public function __construct(protected ApprovalService $approvals)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:adjustments.view', only: ['index', 'show', 'export']),
            new Middleware('can:adjustments.create', only: ['create', 'store']),
            new Middleware('can:adjustments.update', only: ['edit', 'update']),
            new Middleware('can:adjustments.delete', only: ['destroy']),
            new Middleware('can:adjustments.post', only: ['submit', 'withdraw']),
            new Middleware('can:adjustments.approve', only: ['approve']),
        ];
    }

    /**
     * Excel penyesuaian stok sesuai saringan yang aktif. Lembar "Detail
     * Barang" memuat saldo tercatat, hasil hitung, dan selisih tiap barang.
     */
    public function export(Request $request): StreamedResponse
    {
        $documents = function () use ($request) {
            $number = 0;

            foreach ($this->filtered($request)->with('user', 'approver', 'items')->withCount('items')->lazy(500) as $adjustment) {
                $differences = $adjustment->items->map(fn ($item) => $item->difference());

                yield [
                    ++$number,
                    $adjustment->date,
                    $adjustment->code,
                    $adjustment->bucketLabel(),
                    $adjustment->reason,
                    $adjustment->statusLabel(),
                    $adjustment->items_count,
                    (int) $differences->filter(fn ($value) => $value > 0)->sum(),
                    (int) -$differences->filter(fn ($value) => $value < 0)->sum(),
                    (int) $differences->sum(),
                    $adjustment->user?->name,
                    $adjustment->approver?->name,
                    $adjustment->note,
                ];
            }
        };

        $items = function () use ($request) {
            foreach ($this->filtered($request)->with('items.product')->lazy(500) as $adjustment) {
                foreach ($adjustment->items as $item) {
                    yield [
                        $adjustment->date,
                        $adjustment->code,
                        $adjustment->bucketLabel(),
                        $adjustment->reason,
                        $adjustment->statusLabel(),
                        $item->product?->sku,
                        $item->product?->name,
                        (int) $item->system_quantity,
                        (int) $item->actual_quantity,
                        $item->difference(),
                        $item->applied_difference,
                        $item->note,
                    ];
                }
            }
        };

        return TableExport::make('Penyesuaian Stok')
            ->note(collect([
                'Tanggal: '.DateRange::fromRequest($request)->label(),
                $request->filled('status') ? 'Status: '.$request->string('status') : null,
                $request->filled('reason') ? 'Alasan: '.$request->string('reason') : null,
                $request->filled('bucket') ? 'Saldo: '.(StockAdjustment::buckets()[$request->string('bucket')->value()] ?? '') : null,
                $request->filled('search') ? 'Cari: '.$request->string('search')->trim() : null,
            ])->filter()->implode(' · '))
            ->sheet('Dokumen', [
                ['No', 'number'],
                ['Tanggal', 'date'],
                ['No. Dokumen', 'text'],
                ['Saldo', 'text'],
                ['Alasan', 'text'],
                ['Status', 'text'],
                ['Jumlah Barang', 'number'],
                ['Total Tambah', 'sum'],
                ['Total Kurang', 'sum'],
                ['Selisih Bersih', 'sum'],
                ['Dibuat Oleh', 'text'],
                ['Disetujui Oleh', 'text'],
                ['Catatan', 'text'],
            ], $documents())
            ->sheet('Detail Barang', [
                ['Tanggal', 'date'],
                ['No. Dokumen', 'text'],
                ['Saldo', 'text'],
                ['Alasan', 'text'],
                ['Status', 'text'],
                ['SKU', 'text'],
                ['Nama Barang', 'text'],
                ['Saldo Tercatat', 'number'],
                ['Hasil Hitung', 'number'],
                ['Selisih', 'sum'],
                ['Selisih Dibukukan', 'number'],
                ['Catatan', 'text'],
            ], $items())
            ->download('penyesuaian-stok-'.now()->format('Y-m-d-Hi').'.xlsx');
    }

    /**
     * Saringan yang sama untuk tabel di layar dan berkas export.
     */
    protected function filtered(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        return StockAdjustment::query()
            ->inWarehouse($request->input('warehouse'))
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('reason'), fn ($query) => $query->where('reason', $request->string('reason')))
            ->when(array_key_exists($request->string('bucket')->value(), StockAdjustment::buckets()),
                fn ($query) => $query->where('bucket', $request->string('bucket')->value()))
            ->dateBetween(DateRange::fromRequest($request))
            ->latest('date')
            ->latest('id');
    }

    public function index(Request $request): View
    {
        $adjustments = $this->filtered($request)
            ->with(['user', 'items', 'warehouse:id,name'])
            ->withCount('items')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'date' => fn ($query, $dir) => $query->orderBy('date', $dir)->orderBy('id', $dir),
                'reason' => 'reason',
                'items' => 'items_count',
                'status' => 'status',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.adjustments.index', [
            'warehouses' => Warehouse::options(),
            'adjustments' => $adjustments,
            'reasons' => [...StockAdjustment::reasons(), ...StockAdjustment::legacyReasons()],
        ]);
    }

    public function create(): View
    {
        return view('admin.adjustments.create', [
            'warehouses' => Warehouse::options(),
            'warehouse_stocks' => $this->warehouseStocks(),
            'adjustment' => null,
            'code' => StockAdjustment::nextCode(),
            'products' => $this->products(),
            'reasons' => StockAdjustment::reasons(),
        ]);
    }

    public function store(StoreStockAdjustmentRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $adjustment = DB::transaction(function () use ($data) {
            $adjustment = StockAdjustment::create([
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'code' => StockAdjustment::nextCode(),
                'date' => $data['date'],
                'bucket' => $data['bucket'],
                'reason' => $data['reason'],
                'note' => $data['note'] ?? null,
                'status' => StockAdjustment::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $adjustment->items()->createMany($this->buildLines($data['items'] ?? [], $data['bucket'], $adjustment->warehouseId()));

            return $adjustment;
        });

        if ($request->boolean('submit')) {
            return $this->submit($request, $adjustment)
                ->setTargetUrl(route('admin.adjustments.show', $adjustment));
        }

        return redirect()
            ->route('admin.adjustments.show', $adjustment)
            ->with('success', "Draft {$adjustment->code} berhasil disimpan.");
    }

    public function show(StockAdjustment $adjustment): View
    {
        $adjustment->load(['warehouse', 'items.product', 'user', 'submitter', 'approver', 'rejecter']);

        return view('admin.adjustments.show', compact('adjustment'));
    }

    public function edit(StockAdjustment $adjustment): View|RedirectResponse
    {
        if (! $adjustment->isEditable()) {
            return redirect()
                ->route('admin.adjustments.show', $adjustment)
                ->with('error', $adjustment->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disesuaikan tidak dapat diubah.');
        }

        return view('admin.adjustments.edit', [
            'warehouses' => Warehouse::options(),
            'warehouse_stocks' => $this->warehouseStocks(),
            'adjustment' => $adjustment->load('items.product'),
            'code' => $adjustment->code,
            'products' => $this->products(),
            'reasons' => StockAdjustment::reasonsFor($adjustment),
        ]);
    }

    public function update(UpdateStockAdjustmentRequest $request, StockAdjustment $adjustment): RedirectResponse
    {
        if (! $adjustment->isEditable()) {
            return back()->with('error', 'Dokumen ini tidak lagi bisa diubah.');
        }

        $data = $request->validated();

        $saved = DB::transaction(function () use ($adjustment, $data) {
            if (! $adjustment->lockForEditing()) {
                return false;
            }

            $adjustment->update([
                'warehouse_id' => $data['warehouse_id'] ?? $adjustment->warehouse_id,
                'date' => $data['date'],
                'bucket' => $data['bucket'],
                'reason' => $data['reason'],
                'note' => $data['note'] ?? null,
            ]);

            $adjustment->items()->delete();
            $adjustment->items()->createMany($this->buildLines($data['items'] ?? [], $data['bucket'], $adjustment->warehouseId()));

            return true;
        });

        if (! $saved) {
            return back()->with('error', $adjustment::staleEditMessage());
        }

        if ($request->boolean('submit')) {
            return $this->submit($request, $adjustment->refresh())
                ->setTargetUrl(route('admin.adjustments.show', $adjustment));
        }

        return redirect()
            ->route('admin.adjustments.show', $adjustment)
            ->with('success', "Dokumen {$adjustment->code} berhasil diperbarui.");
    }

    /**
     * Ajukan penyesuaian. Pengguna berwenang langsung menerapkannya.
     */
    public function submit(Request $request, StockAdjustment $adjustment): RedirectResponse
    {
        $adjustment->load('items.product');

        $selfApprove = $this->approvals->maySelfApprove($adjustment, $request->user(), 'adjustments.approve');

        try {
            $selfApprove
                ? $this->approvals->submitAndApprove($adjustment)
                : $this->approvals->submit($adjustment);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', $selfApprove
            ? "Penyesuaian {$adjustment->code} diterapkan. Stok sudah diperbarui."
            : "Penyesuaian {$adjustment->code} diajukan dan menunggu persetujuan.");
    }

    public function approve(StockAdjustment $adjustment): RedirectResponse
    {
        $adjustment->load('items.product');

        try {
            $this->approvals->approve($adjustment);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Penyesuaian {$adjustment->code} disetujui. Stok sudah diperbarui.");
    }

    public function withdraw(StockAdjustment $adjustment): RedirectResponse
    {
        try {
            $this->approvals->withdraw($adjustment);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Pengajuan {$adjustment->code} ditarik kembali ke draft.");
    }

    public function destroy(StockAdjustment $adjustment): RedirectResponse
    {
        if (! $adjustment->isEditable()) {
            return back()->with('error', $adjustment->isPending()
                ? 'Dokumen sedang menunggu persetujuan dan tidak dapat dihapus.'
                : 'Dokumen yang sudah disesuaikan tidak dapat dihapus.');
        }

        $deleted = DB::transaction(fn () => $adjustment->lockForEditing() && $adjustment->delete());

        if (! $deleted) {
            return back()->with('error', $adjustment::staleEditMessage());
        }

        return redirect()
            ->route('admin.adjustments.index')
            ->with('success', 'Dokumen penyesuaian berhasil dihapus.');
    }

    /**
     * Saldo tercatat diambil dari server, bukan dari kiriman form, supaya
     * pembandingnya tidak bisa dikarang.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    protected function buildLines(array $lines, string $bucket, int $warehouseId): array
    {
        // Saldo gudang dokumen ini, bukan total semua gudang.
        $column = StockAdjustment::columnFor($bucket);
        $stock = collect(\App\Models\WarehouseStock::breakdown(collect($lines)->pluck('product_id')))
            ->map(fn (array $rows) => (int) ($rows[$warehouseId][$column] ?? 0));

        return collect($lines)
            ->groupBy('product_id')
            ->map(fn ($group, $productId) => [
                'product_id' => (int) $productId,
                'system_quantity' => (int) ($stock[$productId] ?? 0),
                // Baris kembar memakai hasil hitung terakhir, bukan dijumlahkan.
                'actual_quantity' => (int) $group->last()['actual_quantity'],
                'note' => $group->pluck('note')->filter()->implode(', ') ?: null,
            ])
            ->values()
            ->all();
    }

    /**
     * Katalog barang untuk editor baris.
     *
     * Paket bundling tidak ikut: ia tidak punya saldo yang bisa disesuaikan.
     * Yang berselisih dengan kenyataan selalu barang yang ada di rak.
     */
    protected function products()
    {
        return Product::singles()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * Saldo per gudang untuk editor (product_id => warehouse_id => saldo),
     * hanya bila ada lebih dari satu gudang. Dengan satu gudang, saldo
     * barang sudah sama dengan saldo gudang.
     *
     * @return array<int, array<int, array{stock: int, damaged_stock: int}>>
     */
    protected function warehouseStocks(): array
    {
        return Warehouse::isMulti() ? \App\Models\WarehouseStock::breakdown(null) : [];
    }
}
