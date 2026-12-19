<?php

namespace App\Http\Controllers\Admin;

use App\Models\Warehouse;
use App\Http\Controllers\Controller;
use App\Support\DateRange;
use App\Http\Requests\Admin\StoreInboundRequest;
use App\Http\Requests\Admin\UpdateInboundRequest;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ApprovalService;
use App\Services\InboundExportService;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InboundController extends Controller implements HasMiddleware
{
    public function __construct(protected ApprovalService $approvals)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:inbounds.view', only: ['index', 'show']),
            new Middleware('can:inbounds.export', only: ['export']),
            new Middleware('can:inbounds.create', only: ['create', 'store']),
            new Middleware('can:inbounds.update', only: ['edit', 'update']),
            new Middleware('can:inbounds.delete', only: ['destroy']),
            new Middleware('can:inbounds.post', only: ['submit', 'withdraw']),
            new Middleware('can:inbounds.approve', only: ['approve']),
        ];
    }

    public function index(Request $request): View
    {
        $inbounds = $this->filtered($request)
            // Nama pemasok tampil di setiap baris tabel.
            ->with(['user', 'supplier', 'warehouse:id,name'])
            ->withCount('items')
            ->withSum('items', 'quantity')
            ->latest('date')
            ->latest('id')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => 'code',
                'date' => fn ($query, $dir) => $query->orderBy('date', $dir)->orderBy('id', $dir),
                'supplier' => fn ($query, $dir) => $query->orderBy(
                    Supplier::select('name')->whereColumn('suppliers.id', 'inbounds.supplier_id'), $dir
                )->orderBy('supplier', $dir),
                'items' => 'items_count',
                'quantity' => 'items_sum_quantity',
                'status' => 'status',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        // Angka untuk chip status di tampilan Next.js: saringan cari dan
        // tanggal ikut berlaku, saringan status tidak.
        $statusCounts = Inbound::query()
            ->search($request->string('search')->trim()->value())
            ->dateBetween(DateRange::fromRequest($request))
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->orderBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count) => (int) $count);

        return view('admin.inbounds.index', [
            'warehouses' => Warehouse::options(),
            'inbounds' => $inbounds,
            'status_counts' => $statusCounts,
        ]);

        return view('admin.inbounds.index', compact('inbounds'));
    }

    /**
     * Unduh daftar penerimaan barang beserta ringkasannya sebagai Excel.
     */
    public function export(Request $request, InboundExportService $exporter): StreamedResponse
    {
        return $exporter->download(
            $this->filtered($request),
            [
                'search' => $request->string('search')->trim()->value() ?: null,
                'status' => $request->string('status')->value() ?: null,
                'range' => DateRange::fromRequest($request),
            ],
            'penerimaan-barang-'.now()->format('Y-m-d-Hi').'.xlsx',
        );
    }

    /**
     * Filter yang sama dipakai tabel di layar maupun berkas export, supaya
     * keduanya tidak pernah bercerita beda.
     */
    protected function filtered(Request $request): Builder
    {
        return Inbound::query()
            ->inWarehouse($request->input('warehouse'))
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->dateBetween(DateRange::fromRequest($request));
    }

    public function create(): View
    {
        return view('admin.inbounds.create', [
            'warehouses' => Warehouse::options(),
            'inbound' => null,
            'code' => Inbound::nextCode(),
            'products' => $this->products(),
            'suppliers' => $this->suppliers(),
            'openReturns' => $this->openSupplierReturns(),
            'locations' => $this->locationOptions(),
        ]);
    }

    public function store(StoreInboundRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $inbound = DB::transaction(function () use ($data) {
            $inbound = Inbound::create([
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'code' => Inbound::nextCode(),
                'date' => $data['date'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'status' => Inbound::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $inbound->items()->createMany($this->mergeLines($data['items'] ?? []));

            return $inbound;
        });

        // Tombol "Simpan & Ajukan" langsung memasukkan dokumen ke alur persetujuan.
        if ($request->boolean('submit')) {
            return $this->submit($request, $inbound)
                ->setTargetUrl(route('admin.inbounds.show', $inbound));
        }

        return redirect()
            ->route('admin.inbounds.show', $inbound)
            ->with('success', "Draft {$inbound->code} berhasil disimpan.");
    }

    public function show(Inbound $inbound): View
    {
        $inbound->load(['items.product', 'items.location:id,code', 'user']);

        // Relasi persetujuan dibaca tampilan Next.js.
        $inbound->load(['warehouse', 'supplier', 'submitter', 'approver', 'rejecter'])->loadCount('cartons');

        return view('admin.inbounds.show', [
            'inbound' => $inbound,
            // Total berat & CBM penerimaan (docs/BERAT-DIMENSI.md).
            'measure' => \App\Support\Measure::totalForIds($inbound->items->map(fn ($item) => [
                $item->product_id, $item->quantity, $item->carton_quantity, $item->units_per_carton,
            ])),
        ]);
    }

    public function edit(Inbound $inbound): View|RedirectResponse
    {
        if (! $inbound->isEditable()) {
            return redirect()
                ->route('admin.inbounds.show', $inbound)
                ->with('error', $inbound->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat diubah.');
        }

        return view('admin.inbounds.edit', [
            'warehouses' => Warehouse::options(),
            'inbound' => $inbound->load('items.product', 'items.location:id,code'),
            'code' => $inbound->code,
            'products' => $this->products(),
            'suppliers' => $this->suppliers(),
            'openReturns' => $this->openSupplierReturns(),
            'locations' => $this->locationOptions(),
        ]);
    }

    public function update(UpdateInboundRequest $request, Inbound $inbound): RedirectResponse
    {
        if (! $inbound->isEditable()) {
            return back()->with('error', $inbound->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat diubah.');
        }

        $data = $request->validated();

        $saved = DB::transaction(function () use ($inbound, $data) {
            if (! $inbound->lockForEditing()) {
                return false;
            }

            $inbound->update([
                'warehouse_id' => $data['warehouse_id'] ?? $inbound->warehouse_id,
                'date' => $data['date'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
            ]);

            $inbound->items()->delete();
            $inbound->items()->createMany($this->mergeLines($data['items'] ?? []));

            return true;
        });

        if (! $saved) {
            return back()->with('error', $inbound::staleEditMessage());
        }

        if ($request->boolean('submit')) {
            return $this->submit($request, $inbound->refresh())
                ->setTargetUrl(route('admin.inbounds.show', $inbound));
        }

        return redirect()
            ->route('admin.inbounds.show', $inbound)
            ->with('success', "Dokumen {$inbound->code} berhasil diperbarui.");
    }

    /**
     * Ajukan dokumen untuk disetujui. Pengguna yang berwenang menyetujui
     * langsung diproses tanpa perlu antre.
     */
    public function submit(Request $request, Inbound $inbound): RedirectResponse
    {
        $inbound->load('items.product');

        $selfApprove = $this->approvals->maySelfApprove($inbound, $request->user(), 'inbounds.approve');

        try {
            $selfApprove
                ? $this->approvals->submitAndApprove($inbound)
                : $this->approvals->submit($inbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', $selfApprove
            ? "Penerimaan barang {$inbound->code} disetujui. Stok telah bertambah."
            : "Penerimaan barang {$inbound->code} diajukan dan menunggu persetujuan.");
    }

    /**
     * Setujui dokumen yang sedang diajukan.
     */
    public function approve(Inbound $inbound): RedirectResponse
    {
        $inbound->load('items.product');

        try {
            $this->approvals->approve($inbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Penerimaan barang {$inbound->code} disetujui. Stok telah bertambah.");
    }

    /**
     * Tarik kembali pengajuan menjadi draft.
     */
    public function withdraw(Inbound $inbound): RedirectResponse
    {
        try {
            $this->approvals->withdraw($inbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Pengajuan {$inbound->code} ditarik kembali ke draft.");
    }

    public function destroy(Inbound $inbound): RedirectResponse
    {
        if (! $inbound->isEditable()) {
            return back()->with('error', $inbound->isPending()
                ? 'Dokumen sedang menunggu persetujuan dan tidak dapat dihapus.'
                : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat dihapus.');
        }

        $deleted = DB::transaction(fn () => $inbound->lockForEditing() && $inbound->delete());

        if (! $deleted) {
            return back()->with('error', $inbound::staleEditMessage());
        }

        return redirect()
            ->route('admin.inbounds.index')
            ->with('success', 'Dokumen penerimaan barang berhasil dihapus.');
    }

    /**
     * Gabungkan baris dengan barang yang sama agar tidak dobel.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    protected function mergeLines(array $lines): array
    {
        // Satu baris per barang per lokasi rak per batch: barang yang sama
        // boleh dibagi ke beberapa rak dan beberapa batch.
        return collect($lines)
            ->groupBy(fn ($line) => $line['product_id'].'|'.($line['location_id'] ?? '').'|'.($line['lot_code'] ?? '').'|'.($line['expiry_date'] ?? ''))
            ->map(fn ($group) => [
                'product_id' => (int) $group->first()['product_id'],
                'location_id' => filled($group->first()['location_id'] ?? null) ? (int) $group->first()['location_id'] : null,
                'lot_code' => $group->first()['lot_code'] ?? null,
                'expiry_date' => $group->first()['expiry_date'] ?? null,
                'quantity' => (int) $group->sum('quantity'),
                'carton_quantity' => (int) $group->sum('carton_quantity'),
                'loose_quantity' => (int) $group->sum('loose_quantity'),
                'units_per_carton' => $group->pluck('units_per_carton')->filter()->first(),
                'damaged_quantity' => (int) $group->sum('damaged_quantity'),
                'note' => $group->pluck('note')->filter()->implode(', ') ?: null,
            ])
            ->values()
            ->all();
    }

    /**
     * Lokasi rak aktif semua gudang untuk kolom Lokasi di editor baris
     * (disaring per gudang di layar). Kosong bila modul Lokasi Rak mati.
     */
    protected function locationOptions()
    {
        return app(\App\Locations\LocationLedger::class)->enabled() ? \App\Models\WarehouseLocation::options() : [];
    }

    /**
     * Katalog barang untuk editor baris.
     *
     * Paket bundling tidak ikut: tidak ada wujudnya yang bisa diterima dari
     * pemasok. Disaring di sini, bukan hanya ditolak validasi, supaya pilihan
     * yang mustahil tidak pernah muncul di layar.
     */
    protected function products()
    {
        return Product::singles()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * Retur ke pemasok yang masih ditunggu, dikelompokkan per pemasok.
     * Ditampilkan di form saat pemasoknya dipilih, supaya barang pengganti
     * dicatat di dokumen returnya, bukan sebagai barang masuk biasa.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    protected function openSupplierReturns(): array
    {
        return \App\Models\DamagedDisposal::openSupplierReturns()
            ->whereNotNull('supplier_id')
            ->with('items')
            ->oldest('date')
            ->get()
            ->groupBy('supplier_id')
            ->map(fn ($returns) => $returns->map(fn ($return) => [
                'code' => $return->code,
                'url' => route('admin.disposals.show', $return),
                'status' => $return->returnStatusLabel(),
                'units' => $return->outstandingQuantity(),
            ])->values()->all())
            ->all();
    }

    protected function suppliers()
    {
        return Supplier::where('is_active', true)->orderBy('name')->get();
    }
}
