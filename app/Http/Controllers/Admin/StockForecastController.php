<?php

namespace App\Http\Controllers\Admin;

use App\Access\FieldAccess;
use App\Automation\RestockPlanner;
use App\Http\Controllers\Controller;
use App\Inventory\Forecast\ForecastRow;
use App\Inventory\Forecast\ForecastSettings;
use App\Inventory\Forecast\StockForecaster;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\TableExport;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Prediksi Restock & Stok Mati (modul stock_forecast). Lihat
 * docs/PREDIKSI-STOK.md.
 *
 * Tab "Akan Habis": kecepatan jual, tanggal habis, batas pesan, saran
 * jumlah, dan draf PO sekali klik. Tab "Stok Mati": barang bersisa stok
 * yang tidak laku N hari, beserta nilai yang tertahan (butuh fields.cost).
 */
class StockForecastController extends Controller implements HasMiddleware
{
    public const TABS = ['habis' => 'Akan Habis', 'mati' => 'Stok Mati'];

    /** Saringan tab Akan Habis. */
    public const VIEWS = [
        'perlu' => 'Perlu dipesan',
        'segera' => 'Pesan minggu ini',
        'dipesan' => 'Sudah dipesan',
        'semua' => 'Semua barang',
    ];

    public const SORTS = [
        'habis' => ['mendesak' => 'Paling mendesak', 'laku' => 'Paling laku', 'jumlah' => 'Saran pesan terbanyak', 'nama' => 'Nama barang'],
        'mati' => ['lama' => 'Paling lama tidak laku', 'nilai' => 'Nilai tertahan terbesar', 'stok' => 'Stok terbanyak', 'nama' => 'Nama barang'],
    ];

    public function __construct(private readonly StockForecaster $forecaster) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:stock-forecast.view'),
            new Middleware('can:stock-forecast.export', only: ['export']),
            new Middleware('can:purchase-orders.create', only: ['draftPurchaseOrders']),
        ];
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $settings = ForecastSettings::current();
        $all = $this->forecaster->rows($settings, $filters['warehouse'], $filters['search'], $filters['category'], activeOnly: $filters['tab'] === 'habis');

        $rows = $this->sorted($this->filtered($all, $filters), $filters);
        $perPage = Listing::perPage($request);
        $page = max(1, $request->integer('page', 1));
        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->map(fn (ForecastRow $row) => $row->toArray())->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('admin.reports.forecast', [
            'filters' => $filters,
            'rows' => $paginator,
            'summary' => $this->summary($all, $filters['tab']),
            'settings' => $settings->toArray() + [
                'reorder_days' => $settings->reorderDays(),
                'soon_days' => $settings->soonDays(),
            ],
            'options' => [
                'tabs' => self::TABS,
                'views' => self::VIEWS,
                'sorts' => $this->sortOptions($filters['tab'], $request),
                'statuses' => ForecastRow::STATUSES,
                'categories' => Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->orderBy('category')->pluck('category'),
                'warehouses' => Warehouse::isMulti() ? Warehouse::options()->map->only(['id', 'code', 'name', 'is_default'])->values() : [],
            ],
            'canDraftPo' => (bool) $request->user()?->can('purchase-orders.create'),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $settings = ForecastSettings::current();
        $rows = $this->sorted($this->filtered(
            $this->forecaster->rows($settings, $filters['warehouse'], $filters['search'], $filters['category'], activeOnly: $filters['tab'] === 'habis'),
            $filters,
        ), $filters);
        $warehouse = $filters['warehouse'] ? Warehouse::query()->whereKey($filters['warehouse'])->value('name') : 'Semua gudang';
        $export = TableExport::make($filters['tab'] === 'mati' ? 'Stok Mati' : 'Prediksi Stok Habis')
            ->note("{$warehouse} · laju jual {$settings->lookbackDays} hari terakhir · waktu tunggu {$settings->leadTimeDays} hari · stok pengaman {$settings->safetyDays} hari · dicetak ".now()->format('d/m/Y H:i'));

        if ($filters['tab'] === 'mati') {
            $export->sheet('Stok Mati', [
                ['SKU', 'text'], ['Nama', 'text'], ['Kategori', 'text'], ['Status Barang', 'text'],
                ['Stok', 'sum'], ['Terakhir Laku', 'text'], ['Hari Tidak Laku', 'number'],
                ['HPP (Rp)', 'number', 'cost'], ['Nilai Tertahan (Rp)', 'sum', 'cost'],
            ], $rows->map(fn (ForecastRow $r) => [
                $r->sku, $r->name, $r->category, $r->active ? 'Aktif' : 'Nonaktif',
                $r->stock, $r->lastSoldAt?->format('Y-m-d') ?? 'Belum pernah', $r->idleDays,
                $r->cost, $r->stockValue(),
            ]));
        } else {
            $export->sheet('Prediksi', [
                ['SKU', 'text'], ['Nama', 'text'], ['Kategori', 'text'],
                ['Stok', 'sum'], ['Terikat Pesanan', 'sum'], ['Tersedia', 'sum'], ['Sedang Dipesan/Diproduksi', 'sum'],
                ['Laju/Hari', 'number'], ['Laju 7 Hari', 'number'], ['Habis Dalam (hari)', 'number'],
                ['Perkiraan Habis', 'text'], ['Pesan Paling Lambat', 'text'], ['Status', 'text'], ['Saran Pesan', 'sum'],
            ], $rows->map(fn (ForecastRow $r) => [
                $r->sku, $r->name, $r->category,
                $r->stock, $r->committed, $r->available, $r->incoming,
                round($r->perDay, 2), round($r->recentPerDay, 2), $r->daysLeft === null ? null : round($r->daysLeft, 1),
                $r->stockoutDate()?->format('Y-m-d'), $r->orderByDate()?->format('Y-m-d'),
                ForecastRow::STATUSES[$r->status], $r->suggested,
            ]));
        }

        return $export->download(($filters['tab'] === 'mati' ? 'stok-mati-' : 'prediksi-stok-').now()->format('Y-m-d-Hi').'.xlsx');
    }

    /**
     * Draf PO untuk barang yang dicentang, sejumlah saran pesannya. Dipecah
     * per pemasok langganan; disambung ke draf otomatis yang sudah ada.
     */
    public function draftPurchaseOrders(Request $request, RestockPlanner $planner): RedirectResponse
    {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_ids.*' => ['integer'],
            'gudang' => ['nullable', 'integer'],
        ]);
        $warehouseId = $this->warehouse($data['gudang'] ?? null);
        $settings = ForecastSettings::current();

        $quantities = $this->forecaster->rows($settings, $warehouseId, activeOnly: true, productIds: array_map('intval', $data['product_ids']))
            ->filter(fn (ForecastRow $row) => $row->suggested > 0)
            ->map(fn (ForecastRow $row) => $row->suggested)
            ->all();

        if ($quantities === []) {
            return back()->with('error', 'Tidak ada barang terpilih yang perlu dipesan (saran pesan 0 atau sudah tertutup PO berjalan).');
        }

        $result = $planner->draftProducts($quantities, $warehouseId, $settings->leadTimeDays);
        $codes = $result['purchase_orders'];
        $message = $codes === []
            ? 'Belum ada draf PO yang dibuat.'
            : 'Draf PO siap diperiksa: '.implode(', ', $codes).' ('.$result['lines'].' baris).';

        if ($result['without_supplier_count'] > 0) {
            $message .= ' '.$result['without_supplier_count'].' barang belum punya pemasok langganan (belum pernah di-PO atau diterima dari pemasok): '
                .implode(', ', array_slice($result['without_supplier'], 0, 10)).'. Buat PO-nya manual.';
        }

        return back()->with($codes === [] ? 'error' : 'success', $message);
    }

    /** @return array{tab: string, view: string, sort: string, search: ?string, category: ?string, warehouse: ?int} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'tab' => ['nullable', Rule::in(array_keys(self::TABS))],
            'view' => ['nullable', Rule::in(array_keys(self::VIEWS))],
            'sort' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'gudang' => ['nullable', 'integer'],
        ]);
        $tab = $data['tab'] ?? 'habis';
        $sorts = $this->sortOptions($tab, $request);
        $sort = $data['sort'] ?? null;

        return [
            'tab' => $tab,
            'view' => $data['view'] ?? 'perlu',
            'sort' => $sort !== null && isset($sorts[$sort]) ? $sort : array_key_first($sorts),
            'search' => trim((string) ($data['search'] ?? '')) ?: null,
            'category' => trim((string) ($data['category'] ?? '')) ?: null,
            'warehouse' => $this->warehouse($data['gudang'] ?? null),
        ];
    }

    /** Gudang pilihan; diabaikan bila modul Multi Gudang tertutup atau bukan gudang aktif. */
    private function warehouse(?int $id): ?int
    {
        if ($id === null || ! Warehouse::moduleEnabled()) {
            return null;
        }

        return Warehouse::query()->active()->whereKey($id)->exists() ? $id : null;
    }

    /** @return array<string, string> */
    private function sortOptions(string $tab, Request $request): array
    {
        $sorts = self::SORTS[$tab];

        // Urut menurut nilai membocorkan urutan HPP: hanya untuk yang boleh melihat HPP.
        if (! FieldAccess::allows($request->user(), 'cost')) {
            unset($sorts['nilai']);
        }

        return $sorts;
    }

    /**
     * @param  Collection<int, ForecastRow>  $rows
     * @return Collection<int, ForecastRow>
     */
    private function filtered(Collection $rows, array $filters): Collection
    {
        if ($filters['tab'] === 'mati') {
            return $rows->filter(fn (ForecastRow $r) => $r->isDead);
        }

        return match ($filters['view']) {
            'perlu' => $rows->filter(fn (ForecastRow $r) => in_array($r->status, [ForecastRow::HABIS, ForecastRow::PESAN], true)),
            'segera' => $rows->filter(fn (ForecastRow $r) => $r->status === ForecastRow::SEGERA),
            'dipesan' => $rows->filter(fn (ForecastRow $r) => $r->status === ForecastRow::DIPESAN || $r->incoming > 0),
            default => $rows,
        };
    }

    /**
     * @param  Collection<int, ForecastRow>  $rows
     * @return Collection<int, ForecastRow>
     */
    private function sorted(Collection $rows, array $filters): Collection
    {
        $byName = fn (ForecastRow $a, ForecastRow $b) => strnatcasecmp($a->name, $b->name);

        $compare = match ($filters['sort']) {
            'laku' => fn (ForecastRow $a, ForecastRow $b) => $b->perDay <=> $a->perDay ?: $byName($a, $b),
            'jumlah' => fn (ForecastRow $a, ForecastRow $b) => $b->suggested <=> $a->suggested ?: $byName($a, $b),
            'nilai' => fn (ForecastRow $a, ForecastRow $b) => ($b->stockValue() ?? -1) <=> ($a->stockValue() ?? -1) ?: $byName($a, $b),
            'stok' => fn (ForecastRow $a, ForecastRow $b) => $b->stock <=> $a->stock ?: $byName($a, $b),
            'nama' => $byName,
            // Belum pernah laku paling atas, lalu yang paling lama diam.
            'lama' => fn (ForecastRow $a, ForecastRow $b) => ($b->idleDays ?? PHP_INT_MAX) <=> ($a->idleDays ?? PHP_INT_MAX) ?: $b->stock <=> $a->stock,
            // Paling mendesak: status, lalu yang paling cepat habis.
            default => fn (ForecastRow $a, ForecastRow $b) => $a->rank() <=> $b->rank()
                ?: ($a->daysLeft ?? PHP_FLOAT_MAX) <=> ($b->daysLeft ?? PHP_FLOAT_MAX)
                ?: $b->perDay <=> $a->perDay
                ?: $byName($a, $b),
        };

        return $rows->sort($compare)->values();
    }

    /**
     * Ringkasan seluruh barang yang lolos pencarian/kategori/gudang (tidak
     * dibatasi saringan status), supaya kartu tidak berubah saat pindah chip.
     *
     * @param  Collection<int, ForecastRow>  $rows
     * @return array<string, int|float|null>
     */
    private function summary(Collection $rows, string $tab): array
    {
        $dead = $rows->filter(fn (ForecastRow $r) => $r->isDead);
        $counts = $rows->countBy(fn (ForecastRow $r) => $r->status);
        $needing = $rows->filter(fn (ForecastRow $r) => $r->needsOrder());

        return [
            'products' => $rows->count(),
            'habis' => (int) ($counts[ForecastRow::HABIS] ?? 0),
            'pesan' => (int) ($counts[ForecastRow::PESAN] ?? 0),
            'segera' => (int) ($counts[ForecastRow::SEGERA] ?? 0),
            'dipesan' => (int) ($counts[ForecastRow::DIPESAN] ?? 0),
            'aman' => (int) ($counts[ForecastRow::AMAN] ?? 0),
            'diam' => (int) ($counts[ForecastRow::DIAM] ?? 0),
            'needing_units' => (int) $needing->sum(fn (ForecastRow $r) => $r->suggested),
            'dead' => $dead->count(),
            'dead_units' => (int) $dead->sum(fn (ForecastRow $r) => $r->stock),
            'dead_never_sold' => $dead->filter(fn (ForecastRow $r) => $r->lastSoldAt === null)->count(),
            // Dibuang otomatis bagi yang tidak berizin fields.cost.
            'stock_value' => round((float) $dead->sum(fn (ForecastRow $r) => $r->stockValue() ?? 0), 2),
            'missing_cost' => $dead->filter(fn (ForecastRow $r) => $r->cost === null)->count(),
        ];
    }
}
