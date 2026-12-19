<?php

namespace App\Http\Controllers\Admin;

use App\Models\Warehouse;
use App\Http\Controllers\Controller;
use App\Support\DateRange;
use App\Http\Requests\Admin\StoreOutboundRequest;
use App\Http\Requests\Admin\UpdateOutboundRequest;
use App\Models\Outbound;
use App\Models\Product;
use App\Services\ApprovalService;
use App\Services\BundleExploder;
use App\Services\TableExport;
use App\Support\BundledLines;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutboundController extends Controller implements HasMiddleware
{
    public function __construct(
        protected ApprovalService $approvals,
        protected BundleExploder $exploder,
    ) {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:outbounds.view', only: ['index', 'show', 'export']),
            new Middleware('can:outbounds.create', only: ['create', 'store']),
            new Middleware('can:outbounds.update', only: ['edit', 'update']),
            new Middleware('can:outbounds.delete', only: ['destroy']),
            new Middleware('can:outbounds.post', only: ['submit', 'withdraw']),
            new Middleware('can:outbounds.approve', only: ['approve']),
        ];
    }

    /**
     * Excel dokumen penjualan manual sesuai saringan yang aktif: satu lembar per
     * dokumen, satu lembar per barang.
     */
    public function export(Request $request): StreamedResponse
    {
        $documents = function () use ($request) {
            $number = 0;

            foreach ($this->filtered($request)
                ->with('user', 'approver')
                ->withCount('items')
                ->withSum('items', 'quantity')
                ->withSum('items', 'scanned_quantity')
                ->lazy(500) as $outbound) {
                yield [
                    ++$number,
                    $outbound->date,
                    $outbound->code,
                    $outbound->recipient,
                    $outbound->stageLabel(),
                    $outbound->items_count,
                    $outbound->totalQuantity(),
                    $outbound->totalScanned(),
                    $outbound->sale_amount !== null ? (int) round((float) $outbound->sale_amount) : null,
                    $outbound->posted_at,
                    $outbound->user?->name,
                    $outbound->approver?->name,
                    $outbound->note,
                ];
            }
        };

        $items = function () use ($request) {
            foreach ($this->filtered($request)->with('items.product')
                ->withSum('items', 'quantity')
                ->withSum('items', 'scanned_quantity')
                ->lazy(500) as $outbound) {
                foreach ($outbound->items as $item) {
                    yield [
                        $outbound->date,
                        $outbound->code,
                        $outbound->recipient,
                        $outbound->stageLabel(),
                        $item->product?->sku,
                        $item->product?->name,
                        (int) $item->quantity,
                        (int) $item->scanned_quantity,
                        $item->note,
                    ];
                }
            }
        };

        return TableExport::make('Penjualan Manual')
            ->note(collect([
                'Tanggal: '.DateRange::fromRequest($request)->label(),
                $request->filled('status') ? 'Tahap: '.(Outbound::stages()[$request->string('status')->value()]['label'] ?? $request->string('status')) : null,
                $request->filled('search') ? 'Cari: '.$request->string('search')->trim() : null,
            ])->filter()->implode(' · '))
            ->sheet('Dokumen', [
                ['No', 'number'],
                ['Tanggal', 'date'],
                ['No. Dokumen', 'text'],
                ['Penerima', 'text'],
                ['Tahap', 'text'],
                ['Jumlah Baris', 'number'],
                ['Total Qty', 'sum'],
                ['Sudah Discan', 'sum'],
                ['Total Harga Jual (Rp)', 'sum', 'selling_price'],
                ['Dikirim', 'datetime'],
                ['Dibuat Oleh', 'text'],
                ['Disetujui Oleh', 'text'],
                ['Catatan', 'text'],
            ], $documents())
            ->sheet('Detail Barang', [
                ['Tanggal', 'date'],
                ['No. Dokumen', 'text'],
                ['Penerima', 'text'],
                ['Tahap', 'text'],
                ['SKU', 'text'],
                ['Nama Barang', 'text'],
                ['Qty', 'sum'],
                ['Discan', 'sum'],
                ['Catatan', 'text'],
            ], $items())
            ->download('penjualan-manual-'.now()->format('Y-m-d-Hi').'.xlsx');
    }

    /**
     * Saringan yang sama untuk tabel di layar dan berkas export.
     *
     * Hanya penjualan manual (reguler). Dokumen pesanan marketplace dibuat
     * otomatis oleh QC Kemas dan dibuka dari halaman Pesanan.
     */
    protected function filtered(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        return Outbound::query()
            ->inWarehouse($request->input('warehouse'))
            ->where('type', Outbound::TYPE_REGULAR)
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('status'), fn ($query) => $query->atStage($request->string('status')->value()))
            ->dateBetween(DateRange::fromRequest($request))
            ->latest('date')
            ->latest('id');
    }

    public function index(Request $request): View
    {
        $outbounds = $this->filtered($request)
            ->with('user', 'warehouse:id,name')
            ->withCount('items')
            ->withSum('items', 'quantity')
            // Progres scan dinilai dari jumlahnya, jadi baris barang tidak
            // perlu dimuat satu per satu hanya untuk menampilkan badge.
            ->withSum('items', 'scanned_quantity')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'date' => fn ($query, $dir) => $query->orderBy('date', $dir)->orderBy('id', $dir),
                'recipient' => 'recipient',
                'quantity' => 'items_sum_quantity',
                'status' => 'status',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.outbounds.index', [
            'warehouses' => Warehouse::options(),
            'outbounds' => $outbounds,
        ] + ([
            // Pilihan dan angka chip tahap untuk tampilan Next.js. Saringan
            // cari dan tanggal ikut berlaku, saringan tahap tidak.
            'stages' => Outbound::manualStages(),
            'stage_counts' => collect(Outbound::manualStages())->map(fn ($stage, $key) => Outbound::query()
                ->where('type', Outbound::TYPE_REGULAR)
                ->search($request->string('search')->trim()->value())
                ->atStage($key)
                ->dateBetween(DateRange::fromRequest($request))
                ->count()),
        ]));
    }

    public function create(): View
    {
        // Form ini hanya untuk penjualan manual. Dokumen pesanan marketplace
        // dibuat oleh QC Kemas dari data resi.
        return view('admin.outbounds.create', [
            'warehouses' => Warehouse::options(),
            'outbound' => null,
            'code' => Outbound::nextCode(),
            'products' => $this->products(),
            'defaultType' => Outbound::TYPE_REGULAR,
        ]);
    }

    public function store(StoreOutboundRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $outbound = DB::transaction(function () use ($data) {
            $outbound = Outbound::create([
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'code' => Outbound::nextCode(),
                'date' => $data['date'],
                'type' => $data['type'],
                'recipient' => $data['recipient'],
                'tracking_number' => $data['tracking_number'] ?? null,
                'note' => $data['note'] ?? null,
                'sale_amount' => \App\Access\FieldAccess::allows(auth()->user(), 'selling_price')
                    ? ($data['sale_amount'] ?? null) : null,
                'status' => Outbound::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $lines = $this->buildLines($data['items'] ?? [], null, $data['bundles'] ?? []);

            $outbound->items()->createMany($lines->items);
            $outbound->bundles()->createMany($lines->bundles);

            return $outbound;
        });

        // Pengiriman marketplace wajib lewat verifikasi scan lebih dulu.
        if ($outbound->isMarketplace()) {
            return redirect()
                ->route('admin.outbounds.scan', $outbound)
                ->with('success', "Dokumen {$outbound->code} dibuat. Lanjutkan dengan scan resi dan barang.");
        }

        if ($request->boolean('submit')) {
            return $this->submit($request, $outbound)
                ->setTargetUrl(route('admin.outbounds.show', $outbound));
        }

        return redirect()
            ->route('admin.outbounds.show', $outbound)
            ->with('success', "Draft {$outbound->code} berhasil disimpan.");
    }

    public function show(Outbound $outbound): View
    {
        $outbound->load(['items.product', 'bundles.bundle', 'user', 'shipmentOrder']);

        // Relasi persetujuan dibaca tampilan Next.js.
        $outbound->load(['warehouse', 'submitter', 'approver', 'rejecter']);

        // Modul Lokasi Rak: saran lokasi ambil selama barangnya belum keluar.
        $pickLocations = [];
        $ledger = app(\App\Locations\LocationLedger::class);

        if (! $outbound->isPosted() && $ledger->enabled()) {
            $needs = $outbound->items->groupBy('product_id')->map(fn ($items) => (int) $items->sum('quantity'))->all();
            $pickLocations = collect($ledger->suggest($outbound->warehouseId(), $needs))
                ->map(fn ($suggestion) => $suggestion + ['label' => \App\Locations\LocationLedger::describe($suggestion)]);
        }

        // Modul Batch & Kedaluwarsa: batch yang akan terpotong (FIFO/FEFO/LIFO).
        $pickLots = [];
        $lots = app(\App\Lots\LotLedger::class);

        if (! $outbound->isPosted() && $lots->enabled()) {
            $needs = $outbound->items->groupBy('product_id')->map(fn ($items) => (int) $items->sum('quantity'))->all();
            $pickLots = collect($lots->suggest($outbound->warehouseId(), $needs))
                ->map(fn ($suggestion) => $suggestion + ['label' => \App\Lots\LotLedger::describe($suggestion)]);
        }

        return view('admin.outbounds.show', compact('outbound') + [
            'pick_locations' => $pickLocations,
            'pick_lots' => $pickLots,
            // Perkiraan berat & CBM kiriman (docs/BERAT-DIMENSI.md).
            'measure' => \App\Support\Measure::totalForIds($outbound->items->map(fn ($item) => [$item->product_id, $item->quantity]), packCartons: false),
        ]);
    }

    public function edit(Outbound $outbound): View|RedirectResponse
    {
        if (! $outbound->isEditable()) {
            return redirect()
                ->route('admin.outbounds.show', $outbound)
                ->with('error', $outbound->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat diubah.');
        }

        $outbound->load('items.product', 'bundles.bundle');

        return view('admin.outbounds.edit', [
            'warehouses' => Warehouse::options(),
            'outbound' => $outbound,
            'code' => $outbound->code,
            'products' => $this->products($outbound),
            'defaultType' => $outbound->type,
        ] + ([
            // Baris barang lepas (di luar paket) untuk editor baris.
            'loose_items' => $outbound->looseItems()->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => (int) $item->quantity,
                'note' => $item->note,
            ])->values(),
        ]));
    }

    public function update(UpdateOutboundRequest $request, Outbound $outbound): RedirectResponse
    {
        if (! $outbound->isEditable()) {
            return back()->with('error', $outbound->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat diubah.');
        }

        $data = $request->validated();

        // Dibaca sebelum update(): setelahnya nilai lamanya sudah tersapu.
        $trackingChanged = ($data['tracking_number'] ?? null) !== $outbound->tracking_number;
        $typeChanged = $data['type'] !== $outbound->type;

        $saved = DB::transaction(function () use ($outbound, $data, $trackingChanged, $typeChanged) {
            if (! $outbound->lockForEditing()) {
                return false;
            }

            $outbound->update([
                'warehouse_id' => $data['warehouse_id'] ?? $outbound->warehouse_id,
                'date' => $data['date'],
                'type' => $data['type'],
                'recipient' => $data['recipient'],
                'tracking_number' => $data['tracking_number'] ?? null,
                'note' => $data['note'] ?? null,
                // Tanpa izin melihat harga jual, form tidak menerima nilainya;
                // nilai lama dipertahankan, jangan dikosongkan.
                ...(\App\Access\FieldAccess::allows(auth()->user(), 'selling_price')
                    ? ['sale_amount' => $data['sale_amount'] ?? null] : []),
            ]);

            // Baris barang selalu ditulis ulang seluruhnya, jadi hasil scan yang
            // masih sahih harus diselamatkan lebih dulu. Tanpa ini setiap
            // penyimpanan — termasuk yang tidak mengubah apa pun — memulangkan
            // paket yang sudah selesai QC ke titik nol, dan paket itu diam-diam
            // hilang dari antrean Serah Terima Paket.
            $scanned = $outbound->items()->pluck('scanned_quantity', 'product_id');

            $lines = $this->buildLines($data['items'] ?? [], $scanned, $data['bundles'] ?? []);

            $outbound->items()->delete();
            $outbound->bundles()->delete();
            $outbound->items()->createMany($lines->items);
            $outbound->bundles()->createMany($lines->bundles);

            // Verifikasi resi berlaku atas satu nomor tertentu, jadi hanya nomor
            // yang berganti — atau dokumen yang berpindah jenis — yang
            // membatalkannya. Mengetik ulang catatan tidak.
            if ($trackingChanged || $typeChanged) {
                // Tautan ke data import juga milik resi lama; scan resi
                // berikutnya menautkan ulang ke pesanan yang benar.
                $outbound->forceFill(['resi_verified_at' => null, 'shipment_order_id' => null])->save();
            }

            return true;
        });

        if (! $saved) {
            return back()->with('error', $outbound::staleEditMessage());
        }

        if ($outbound->refresh()->isMarketplace()) {
            return redirect()
                ->route('admin.outbounds.scan', $outbound)
                ->with('success', "Dokumen {$outbound->code} diperbarui. ".($trackingChanged
                    ? 'Nomor resi berganti, jadi verifikasinya diulang dari awal.'
                    : 'Hasil scan yang masih cocok tetap tersimpan.'));
        }

        return redirect()
            ->route('admin.outbounds.show', $outbound)
            ->with('success', "Dokumen {$outbound->code} berhasil diperbarui.");
    }

    /**
     * Ajukan dokumen untuk disetujui. Pengguna yang berwenang menyetujui
     * langsung diproses tanpa perlu antre.
     */
    public function submit(Request $request, Outbound $outbound): RedirectResponse
    {
        $outbound->load('items.product');

        $selfApprove = $this->approvals->maySelfApprove($outbound, $request->user(), 'outbounds.approve');

        try {
            $selfApprove
                ? $this->approvals->submitAndApprove($outbound)
                : $this->approvals->submit($outbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', $selfApprove
            ? "{$outbound->documentLabel()} {$outbound->code} disetujui. Stok telah berkurang."
            : "{$outbound->documentLabel()} {$outbound->code} diajukan dan menunggu persetujuan.");
    }

    /**
     * Setujui dokumen yang sedang diajukan.
     */
    public function approve(Outbound $outbound): RedirectResponse
    {
        $outbound->load('items.product');

        try {
            $this->approvals->approve($outbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "{$outbound->documentLabel()} {$outbound->code} disetujui. Stok telah berkurang.");
    }

    /**
     * Tarik kembali pengajuan menjadi draft.
     */
    public function withdraw(Outbound $outbound): RedirectResponse
    {
        try {
            $this->approvals->withdraw($outbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Pengajuan {$outbound->code} ditarik kembali ke draft.");
    }

    public function destroy(Outbound $outbound): RedirectResponse
    {
        if (! $outbound->isEditable()) {
            return back()->with('error', $outbound->isPending()
                ? 'Dokumen sedang menunggu persetujuan dan tidak dapat dihapus.'
                : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat dihapus.');
        }

        // Dokumen yang pernah mengurangi stok lalu dibatalkan tetap disimpan:
        // kartu stok menunjuk ke sini.
        if ($outbound->wasReversed()) {
            return back()->with('error', 'Dokumen ini pernah dikirim lalu dibatalkan, stoknya sudah dikembalikan. Disimpan sebagai jejak kartu stok, jadi tidak bisa dihapus.');
        }

        $deleted = DB::transaction(fn () => $outbound->lockForEditing() && $outbound->delete());

        if (! $deleted) {
            return back()->with('error', $outbound::staleEditMessage());
        }

        return redirect()
            ->route($outbound->isMarketplace() ? 'admin.orders.index' : 'admin.outbounds.index')
            ->with('success', "Dokumen {$outbound->code} berhasil dihapus.");
    }

    /**
     * Baris dokumen dari isian form.
     *
     * Paket bundling dipecah menjadi barang isinya lebih dulu, lalu barang
     * yang sama digabung menjadi satu baris — termasuk bila ia datang dari
     * paket sekaligus dipesan satuan pada dokumen yang sama.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  Collection<int, int>|null  $scanned  hasil scan per barang yang masih boleh dipertahankan
     */
    protected function buildLines(array $lines, ?Collection $scanned = null, array $bundles = []): BundledLines
    {
        /*
            Baris paket dan baris barang masuk ke pemecah sebagai satu daftar.

            Dengan begitu barang yang dipesan lepas dan barang yang sama yang
            datang dari paket digabung oleh aturan yang sama — bukan oleh
            penggabungan kedua yang ditulis khusus di sini dan bisa berbeda
            pendapat dengan yang pertama.
        */
        $exploded = $this->exploder->explode(array_merge(
            collect($bundles)->map(fn (array $row) => [
                'product_id' => (int) $row['bundle_id'],
                'quantity' => (int) $row['quantity'],
            ])->all(),
            $lines,
        ));

        return new BundledLines(
            array_map(fn (array $line) => $line + [
                // Tidak pernah melebihi jumlah yang diminta: baris yang
                // jumlahnya dikurangi tidak boleh tampak lebih dari selesai.
                'scanned_quantity' => min((int) ($scanned[$line['product_id']] ?? 0), $line['quantity']),
            ], $exploded->items),
            $exploded->bundles,
        );
    }

    /**
     * Katalog barang untuk editor baris.
     *
     * Barang yang sudah dinonaktifkan tetapi masih tercantum di dokumen tetap
     * ikut. Tanpa pilihannya, dropdown baris itu jatuh ke kosong dan barisnya
     * lenyap tanpa suara begitu dokumen disimpan ulang.
     */
    protected function products(?Outbound $outbound = null)
    {
        // Paket bundling ikut, tidak seperti dokumen lain: barang keluar
        // justru satu-satunya tempat paket boleh dipesan. Ketersediaannya
        // dihitung sekali di basis data — memanggilnya per baris akan
        // membuat satu katalog berisi puluhan paket menjadi puluhan kueri.
        return Product::withBundleAvailability()
            // Isi tiap paket dimuat sekaligus: editor menyebut berapa unit
            // barang yang dihasilkan satu paket, dan menghitungnya per baris
            // membuat satu katalog berisi puluhan paket menjadi puluhan kueri.
            ->with('bundleComponents')
            ->where('is_active', true)
            ->when($outbound, fn ($query) => $query->orWhereIn('id', $outbound->items->pluck('product_id')))
            ->orderBy('name')
            ->get();
    }
}
