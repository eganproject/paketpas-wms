<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\StockReportExportService;
use App\Services\StockReportService;
use App\Support\StockReportFilters;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laporan stok.
 *
 * Mutasi stok menjawab "apa yang terjadi", laporan ini menjawab "bagaimana
 * hasilnya": barang mana yang berputar cepat, mana yang menumpuk tanpa pernah
 * keluar, dan mana yang akan habis lebih dulu.
 */
class StockReportController extends Controller implements HasMiddleware
{
    public function __construct(protected StockReportService $report)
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
        $filters = StockReportFilters::fromRequest($request);

        // Judul kolom menjadi jalan pintas ke pilihan "Urut" yang sudah ada.
        Listing::presetSort($request, $filters->sort, [
            'nama' => 'asc',
            'keluar' => 'desc',
            'frekuensi' => 'desc',
            'sisa' => 'asc',
        ]);

        $rows = $this->report->paginate($filters, Listing::perPage($request));
        $next = \App\Http\Middleware\NextFrontendResponses::wantsNext($request);
        $computed = [];

        if ($next) {
            // Blade memanggil method baris (badge, rata-rata, label). Baris tetap
            // objek untuk Blade; tampilan Next.js menerima hasil method-nya di sini.
            $computed = $rows->getCollection()->map(fn (\App\Support\StockReportRow $row) => [
                'id' => $row->id,
                'sku' => $row->sku,
                'name' => $row->name,
                'category' => $row->category,
                'unit' => $row->unit,
                'min_stock' => $row->minStock,
                'damaged' => $row->damaged,
                'opening' => $row->opening,
                'incoming' => $row->incoming,
                'outgoing' => $row->outgoing,
                'closing' => $row->closing,
                'last_out_at' => $row->lastOutAt ? \Illuminate\Support\Carbon::parse($row->lastOutAt)->toIso8601String() : null,
                'sold' => $row->sold,
                'frequency' => $row->frequency,
                'per_day' => round($row->perDay(), 4),
                'share' => round($row->share(), 4),
                'share_label' => $row->shareLabel(),
                'cover_label' => $row->coverLabel(),
                'urgency_badge' => $row->urgencyBadge(),
                'movement_badge' => $row->movementBadge(),
            ])->values()->all();
        }

        return view('admin.reports.stock', [
            'filters' => $filters,
            'rows' => $rows,
            'summary' => $this->report->summary($filters),
            'classes' => $this->report->classSummary($filters),
            'categories' => $this->report->categories(),
        ] + ($next ? ['computed' => $computed, 'options' => [
            'views' => StockReportFilters::VIEWS,
            'sorts' => StockReportFilters::SORTS,
            'class_labels' => \App\Support\StockVelocity::classes(),
            'rule_label' => \App\Support\StockContribution::ruleLabel(),
            'period_label' => $filters->label(),
            'from' => $filters->from->toDateString(),
            'to' => $filters->to->toDateString(),
        ]] : []));
    }

    /**
     * Unduh laporan sesuai saringan yang sedang aktif.
     */
    public function export(Request $request, StockReportExportService $exporter): StreamedResponse
    {
        $filters = StockReportFilters::fromRequest($request);

        return $exporter->download(
            $this->report,
            $filters,
            'laporan-stok-'.$filters->from->format('Ymd').'-'.$filters->to->format('Ymd').'.xlsx',
        );
    }
}
