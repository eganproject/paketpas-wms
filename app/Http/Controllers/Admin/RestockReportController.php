<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RestockExportService;
use App\Services\RestockReportService;
use App\Support\RestockFilters;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laporan kebutuhan restock.
 *
 * Laporan Stok menjawab "bagaimana stok bergerak". Halaman ini menjawab satu
 * pertanyaan yang lebih sempit dan lebih mendesak: hari ini perlu memesan apa,
 * berapa banyak.
 */
class RestockReportController extends Controller implements HasMiddleware
{
    public function __construct(protected RestockReportService $report)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:reports.view', only: ['index']),
            new Middleware('can:reports.export', only: ['export']),
        ];
    }

    public function index(Request $request): View
    {
        $filters = RestockFilters::fromRequest($request);

        // Judul kolom menjadi jalan pintas ke pilihan "Urut" yang sudah ada.
        Listing::presetSort($request, $filters->sort, [
            'nama' => 'asc',
            'laku' => 'desc',
            'jumlah' => 'desc',
        ]);

        $rows = $this->report->paginate($filters, Listing::perPage($request));
        $next = \App\Http\Middleware\NextFrontendResponses::wantsNext($request);
        $computed = [];

        if ($next) {
            // Blade memanggil method baris (saran pesan, alasan, badge). Baris
            // tetap objek untuk Blade; tampilan Next.js menerima hasilnya di sini.
            $computed = $rows->getCollection()->map(fn (\App\Support\RestockRow $row) => [
                'id' => $row->id,
                'sku' => $row->sku,
                'name' => $row->name,
                'category' => $row->category,
                'location' => $row->location,
                'unit' => $row->unit,
                'stock' => $row->stock,
                'damaged' => $row->damaged,
                'committed' => $row->committed,
                'min_stock' => $row->minStock,
                'outgoing' => $row->outgoing,
                'available' => $row->available(),
                'per_day' => round($row->perDay(), 4),
                'velocity_30' => round($row->velocity30Days(), 2),
                'suggested' => $row->suggested(),
                'needs_restock' => $row->needsRestock(),
                'is_out_of_stock' => $row->isOutOfStock(),
                'reason' => $row->reason(),
                'cover_label' => $row->coverLabel(),
                'urgency_badge' => $row->urgencyBadge(),
                'movement_badge' => $row->movementBadge(),
            ])->values()->all();
        }

        return view('admin.reports.restock', [
            'filters' => $filters,
            'rows' => $rows,
            'summary' => $this->report->summary($filters),
            'categories' => $this->report->categories(),
        ] + ($next ? ['computed' => $computed, 'options' => [
            'views' => RestockFilters::VIEWS,
            'sorts' => RestockFilters::SORTS,
            'threshold_label' => \App\Support\StockVelocity::thresholdLabel(),
            'period_label' => $filters->label(),
            'days' => $filters->days(),
            'from' => $filters->from->toDateString(),
            'to' => $filters->to->toDateString(),
        ]] : []));
    }

    public function export(Request $request, RestockExportService $exporter): StreamedResponse
    {
        $filters = RestockFilters::fromRequest($request);

        return $exporter->download(
            $this->report,
            $filters,
            'kebutuhan-restock-'.now()->format('Y-m-d-Hi').'.xlsx',
        );
    }
}
