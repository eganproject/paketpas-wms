<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Carton;
use App\Models\Inbound;
use App\Support\CartonLabelLayout;
use App\Support\DateRange;
use App\Support\Listing;
use App\Support\QrCode;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Koli: daftar, hasil scan QR, buka/tutup koli, dan cetak label QR koli.
 *
 * Koli dibuat otomatis saat penerimaan barang yang diisi per koli disetujui
 * (lihat Carton::createForInbound). QR berisi alamat /k/{kode}, jadi bisa
 * dibuka dari kamera HP maupun discan ke kolom cari di halaman Koli.
 */
class CartonController extends Controller implements HasMiddleware
{
    /** Batas satu kali cetak, supaya PDF tetap cepat dibuat. */
    public const MAX_LABELS = 500;

    public static function middleware(): array
    {
        return [
            new Middleware('can:inbounds.view', only: ['index', 'show', 'scan', 'labels']),
            new Middleware('can:inbounds.create', only: ['open', 'reseal']),
        ];
    }

    public function index(Request $request): View|RedirectResponse
    {
        $search = $request->string('search')->trim()->value();

        // Hasil scan (kode atau alamat QR) yang cocok persis langsung membuka kolinya.
        if ($search !== '' && ($carton = Carton::findByScan($search))) {
            return redirect()->route('admin.cartons.show', $carton);
        }

        $cartons = $this->filtered($request)
            ->with(['product:id,sku,name,unit,product_group_id,option1,option2', 'product.group:id,name', 'inbound:id,code,date,supplier_id', 'inbound.supplier:id,name', 'warehouse:id,name'])
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => 'code',
                'quantity' => 'quantity',
                'status' => 'status',
                'created' => fn ($query, $dir) => $query->orderBy('id', $dir),
            ], ['created', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $statusCounts = Carton::query()
            ->search($search ?: null)
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->orderBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count) => (int) $count);

        return view('admin.cartons.index', [
            'cartons' => $cartons,
            'status_counts' => $statusCounts,
            'warehouses' => \App\Models\Warehouse::isMulti() ? \App\Models\Warehouse::options() : [],
        ]);
    }

    protected function filtered(Request $request): Builder
    {
        return Carton::query()
            ->search($request->string('search')->trim()->value() ?: null)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('inbound'), fn ($query) => $query->where('inbound_id', (int) $request->input('inbound')))
            ->when($request->filled('product'), fn ($query) => $query->where('product_id', (int) $request->input('product')))
            ->when($request->filled('warehouse'), fn ($query) => $query->where('warehouse_id', (int) $request->input('warehouse')))
            // Tanggal koli dibuat (saat penerimaan barang disetujui).
            ->tap(fn ($query) => DateRange::constrain($query, 'created_at', $request->input('from'), $request->input('to')));
    }

    /**
     * Halaman hasil scan: asal koli (pemasok, dokumen penerimaan, tanggal
     * masuk, siapa yang menerima dan menyetujui), isinya, dan riwayatnya.
     */
    public function show(Carton $carton): View
    {
        $carton->load([
            'product.group:id,name',
            'warehouse:id,code,name',
            'inbound.supplier:id,code,name',
            'inbound.user:id,name',
            'inbound.approver:id,name',
            'inboundItem',
            'events.user:id,name',
        ]);

        return view('admin.cartons.show', ['carton' => $carton]);
    }

    /** Alamat di dalam QR: /k/{kode} → halaman koli di aplikasi. */
    public function scan(string $code): RedirectResponse
    {
        $carton = Carton::findByScan($code);

        if (! $carton) {
            return redirect()
                ->route('admin.cartons.index', ['search' => Carton::normalizeScan($code)])
                ->with('error', 'Koli '.Carton::normalizeScan($code).' tidak ditemukan.');
        }

        return redirect()->to(url('/app/cartons/detail').'?id='.$carton->id);
    }

    /** Tandai koli sudah dibuka (isinya mulai diambil satuan). */
    public function open(Request $request, Carton $carton): RedirectResponse
    {
        if (! $carton->isSealed()) {
            return back()->with('error', "Koli {$carton->code} sudah ditandai dibuka.");
        }

        DB::transaction(function () use ($carton, $request) {
            $carton->update(['status' => Carton::STATUS_OPENED, 'opened_at' => now()]);
            $carton->record(Carton::EVENT_OPENED, note: $request->string('note')->trim()->value() ?: null);
        });

        return back()->with('success', "Koli {$carton->code} ditandai sudah dibuka.");
    }

    /** Batalkan tanda dibuka (salah scan). */
    public function reseal(Request $request, Carton $carton): RedirectResponse
    {
        if ($carton->isSealed()) {
            return back()->with('error', "Koli {$carton->code} masih utuh.");
        }

        DB::transaction(function () use ($carton, $request) {
            $carton->update(['status' => Carton::STATUS_SEALED, 'opened_at' => null]);
            $carton->record(Carton::EVENT_RESEALED, note: $request->string('note')->trim()->value() ?: null);
        });

        return back()->with('success', "Koli {$carton->code} ditandai utuh lagi.");
    }

    /**
     * PDF label QR koli. Pilih kolinya lewat salah satu: inbound (semua koli
     * satu penerimaan), ids[] (koli tertentu), atau saringan daftar Koli
     * (scope=filtered). Dibuka di tab baru supaya langsung bisa dicetak.
     */
    public function labels(Request $request): Response
    {
        $request->validate([
            'inbound' => ['nullable', 'integer'],
            'ids' => ['nullable', 'array'],
            'ids.*' => ['integer'],
            'layout' => ['nullable', 'string'],
        ]);

        $query = match (true) {
            $request->filled('inbound') => Carton::query()->where('inbound_id', (int) $request->input('inbound')),
            $request->filled('ids') => Carton::query()->whereIn('id', collect((array) $request->input('ids'))->map(fn ($id) => (int) $id)->all()),
            $request->input('scope') === 'filtered' => $this->filtered($request),
            default => null,
        };

        if (! $query) {
            throw ValidationException::withMessages(['ids' => 'Pilih koli yang labelnya mau dicetak.']);
        }

        $total = (clone $query)->count();

        if ($total === 0) {
            throw ValidationException::withMessages(['ids' => 'Tidak ada koli untuk dicetak. Koli dibuat setelah penerimaan per koli disetujui.']);
        }

        if ($total > self::MAX_LABELS) {
            throw ValidationException::withMessages([
                'ids' => 'Maksimal '.self::MAX_LABELS.' label sekali cetak; yang diminta '.number_format($total, 0, ',', '.').'.',
            ]);
        }

        /** @var Collection<int, Carton> $cartons */
        $cartons = $query
            ->with(['product.group:id,name', 'inbound.supplier:id,name'])
            ->orderBy('inbound_id')
            ->orderBy('inbound_item_id')
            ->orderBy('sequence')
            ->get();

        $layout = CartonLabelLayout::get($request->input('layout'));

        $labels = $cartons->map(fn (Carton $carton) => [
            'code' => $carton->code,
            'qr' => QrCode::file(Carton::scanUrl($carton->code)),
            'sku' => $carton->product?->sku ?? '-',
            'name' => Str::limit($carton->product?->isVariant()
                ? trim(($carton->product->group?->name ?? $carton->product->name).' '.$carton->product->variantLabel())
                : ($carton->product?->name ?? '-'), $layout['name_chars'], '…'),
            'quantity' => $carton->quantity,
            'unit' => $carton->product?->unit ?: 'pcs',
            'sequence' => $carton->sequence,
            'sequence_total' => $carton->sequence_total,
            'inbound' => $carton->inbound?->code,
            'date' => $carton->inbound?->date?->format('d/m/Y'),
            'supplier' => Str::limit((string) $carton->inbound?->supplier?->name, $layout['name_chars'] - 8, '…'),
        ])->all();

        Carton::query()->whereIn('id', $cartons->modelKeys())->whereNull('labels_printed_at')->update(['labels_printed_at' => now()]);

        @set_time_limit(120);

        return Pdf::loadView('pdf.carton-labels', [
            'pages' => array_chunk($labels, $layout['per_page']),
            'layout' => $layout,
        ])
            ->setPaper(CartonLabelLayout::paper($layout))
            ->setOption('isFontSubsettingEnabled', true)
            ->stream('label-koli-'.now()->format('Ymd-His').'.pdf');
    }
}
