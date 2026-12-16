<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShipmentImport;
use App\Models\ShipmentOrder;
use App\Services\OrderFileImporter;
use App\Services\ShipmentImportFailureExportService;
use App\Services\ShipmentOrderResolver;
use App\Support\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Import nomor resi dari berkas eksport pesanan TikTok Shop atau Shopee.
 *
 * Data ini menjadi rujukan saat scan resi pada barang keluar marketplace
 * dan pada penerimaan retur.
 */
class ShipmentImportController extends Controller implements HasMiddleware
{
    public function __construct(
        protected OrderFileImporter $importer,
        protected ShipmentOrderResolver $resolver,
    ) {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.view', only: ['index', 'show', 'batches', 'lookup', 'failures']),
            new Middleware('can:imports.create', only: ['create', 'store']),
            new Middleware('can:imports.delete', only: ['destroy']),
            // Unggah berkas resi mati bila pesanan sudah masuk langsung dari
            // toko. Resi lama (detail batch, daftar gagal) tetap terbaca.
            new Middleware(static function (Request $request, \Closure $next) {
                if (! config('channels.import_enabled')) {
                    return redirect()->route('admin.orders.index')
                        ->with('status', 'Import Resi sudah tidak dipakai: pesanan Shopee/TikTok masuk langsung dari toko terhubung, dan pesanan lain dibuat lewat Penjualan Manual.');
                }

                return $next($request);
            }, only: ['create', 'store', 'batches']),
        ];
    }

    /**
     * Halaman "Data Resi" lama.
     *
     * Isinya sama dengan daftar Pesanan (resi, barang, kecocokan SKU), jadi
     * sekarang diarahkan ke sana dengan saringan yang sama. Riwayat berkas
     * import tetap di halaman Riwayat Import.
     */
    public function index(Request $request): RedirectResponse
    {
        $query = array_filter([
            'search' => $request->input('search'),
            'marketplace' => $request->input('marketplace'),
            'courier' => $request->input('courier'),
            'from' => $request->input('from'),
            'to' => $request->input('to'),
            'range' => $request->input('range'),
            'per_page' => $request->input('per_page'),
            'unmatched' => $request->input('match') === 'unmatched' ? 1 : null,
        ], fn ($value) => filled($value));

        return redirect()->route('admin.orders.index', $query, 301);
    }

    public function create(): View
    {
        return view('admin.imports.create');
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        // Diperiksa lewat akhiran berkas, bukan tebakan isi.
        //
        // Aturan `mimes:` menebak jenis berkas dari isinya lewat ekstensi PHP
        // `fileinfo`. Bila ekstensi itu tidak aktif — lazim di shared hosting —
        // tebakannya selalu gagal dan setiap berkas ditolak, termasuk xlsx yang
        // sah. Pembaca spreadsheet di bawah tetap menjadi penjaga sebenarnya:
        // berkas yang isinya bukan spreadsheet ditolak di sana dengan pesan
        // yang menjelaskan.
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv,txt', 'max:20480'],
        ], [
            'file.extensions' => 'Berkas harus berakhiran .xlsx, .xls, atau .csv — hasil eksport langsung dari TikTok Shop atau Shopee.',
            'file.max' => 'Ukuran berkas melebihi 20 MB.',
        ], ['file' => 'berkas']);

        $import = $this->importer->import($request->file('file'));

        $message = ($import->source === 'shopee' ? 'Berkas Shopee: ' : 'Berkas TikTok Shop: ')."{$import->order_count} resi baru dan {$import->item_count} baris barang berhasil diimport.";

        if ($import->skipped_count > 0) {
            $message .= " {$import->skipped_count} resi sudah ada di sistem dan dilewati.";
        }

        if ($import->unmatched_sku_count > 0) {
            $message .= " {$import->unmatched_sku_count} baris memiliki SKU yang belum terdaftar di master barang.";
        }

        if ($import->failed_row_count > 0) {
            $message .= " {$import->failed_row_count} baris gagal diimport — unduh daftarnya untuk melihat alasannya.";
        }

        $level = $import->unmatched_sku_count > 0 || $import->failed_row_count > 0 ? 'error' : 'success';

        // Form import mengunggah lewat AJAX (tanpa memuat ulang halaman) dan
        // meminta JSON. Pesannya tetap disimpan ke sesi supaya tampil di
        // halaman detail yang dibuka sesudahnya. Kesalahan validasi otomatis
        // dijawab 422 berisi JSON oleh Laravel.
        if ($request->expectsJson()) {
            session()->flash($level, $message);

            return response()->json([
                'redirect' => route('admin.imports.show', $import),
                'message' => $message,
            ]);
        }

        return redirect()
            ->route('admin.imports.show', $import)
            ->with($level, $message);
    }

    /**
     * Unduh baris yang gagal diimport beserta alasannya.
     */
    public function failures(ShipmentImport $import, ShipmentImportFailureExportService $exporter): StreamedResponse
    {
        return $exporter->download($import);
    }

    /**
     * Detail satu berkas import.
     */
    public function show(ShipmentImport $import): View
    {
        $import->load('user');
        $import->setRelation('failureSummary', $import->failures()->reorder()
            ->selectRaw('reason, COUNT(*) as total')->groupBy('reason')->orderByDesc('total')->get());

        return view('admin.imports.show', [
            'import' => $import,
            'orders' => $import->orders()->with('items.product')->latest('id')->paginate(Listing::perPage(request())),
        ]);
    }

    /**
     * Riwayat seluruh berkas yang pernah diimport.
     */
    public function batches(): View
    {
        return view('admin.imports.batches', [
            'imports' => ShipmentImport::with('user')
                ->latest('id')
                ->tap(fn ($query) => Listing::sort($query, request(), [
                    'file' => 'filename',
                    'orders' => 'order_count',
                    'items' => 'item_count',
                    'unmatched' => 'unmatched_sku_count',
                    'date' => 'created_at',
                ], ['date', 'desc']))
                ->paginate(Listing::perPage(request())),
        ]);
    }

    public function destroy(ShipmentImport $import): RedirectResponse
    {
        /*
            Resi yang sudah punya dokumen gudang (sedang/selesai QC kemas,
            atau sudah dikirim) tidak ikut dihapus diam-diam. Menghapusnya
            memutus dokumen barang keluar dari pesanannya: marketplace dan
            status batalnya hilang, dan resi itu bisa diimport lalu dikemas
            sekali lagi.
        */
        $processed = $import->orders()->whereHas('outbound')->count();

        if ($processed > 0) {
            return back()->with('error', "Data import ini tidak bisa dihapus: {$processed} resinya sudah diproses di QC Kemas atau sudah dikirim. Resi yang batal cukup ditandai batal di halaman Pesanan.");
        }

        $import->delete();
        ShipmentOrder::forgetFilterOptions();

        return redirect()
            ->route(config('channels.import_enabled') ? 'admin.imports.batches' : 'admin.orders.index')
            ->with('success', 'Data import beserta resinya berhasil dihapus.');
    }

    /**
     * Dipakai form barang keluar / retur untuk menarik isi pesanan
     * berdasarkan nomor resi yang diketik.
     */
    public function lookup(Request $request): JsonResponse
    {
        $code = $request->validate([
            'resi' => ['required', 'string', 'max:191'],
        ])['resi'];

        $order = $this->resolver->resolve($code);

        if (! $order) {
            return response()->json(['found' => false], 404);
        }

        return response()->json(['found' => true] + $this->resolver->toPayload($order));
    }
}
