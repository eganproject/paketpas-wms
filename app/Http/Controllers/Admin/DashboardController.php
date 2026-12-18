<?php

namespace App\Http\Controllers\Admin;

use App\Automation\ShipSlaNotifier;
use App\Http\Controllers\Controller;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\StockMovement;
use App\Support\DateRange;
use App\Support\Navigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController extends Controller implements HasMiddleware
{
    /**
     * Izinnya sudah lama ada di matriks hak akses tetapi tidak pernah benar-
     * benar diperiksa, sehingga siapa pun yang bisa masuk melihat saldo stok,
     * barang menipis, dan mutasi terakhir — angka yang justru paling sensitif.
     *
     * Beranda juga tujuan setelah masuk. Pengguna tanpa izin dashboard (mis.
     * staf packing) diarahkan ke halaman pertama yang boleh dibukanya, bukan
     * disambut halaman galat 403.
     */
    public static function middleware(): array
    {
        return [];
    }

    public function __invoke(Request $request): View|RedirectResponse
    {
        if (! $request->user()->can('dashboard.view')) {
            $home = Navigation::firstPage();
            abort_if($home === null, 403);

            return redirect()->to($home);
        }

        // Angka aktivitas mengikuti periode yang dipilih, bawaannya hari ini.
        // Angka posisi stok (unit, rusak, menipis) selalu keadaan saat ini.
        $range = DateRange::fromRequest($request);

        $stats = [
            /*
                Angka gudang dihitung atas barang yang benar-benar ada di rak.

                Paket bundling tidak punya saldo: menghitungnya sebagai jenis
                barang membuat "Jenis Barang" tidak lagi cocok dengan "Total
                Unit", dan memasukkannya ke stok menipis membuat tiap paket
                mendesak pemesanan barang yang memang tidak pernah dipesan.
            */
            'products' => Product::singles()->count(),
            'stock_units' => (int) Product::singles()->sum('stock'),
            'low_stock' => Product::lowStock()->count(),
            'damaged_units' => (int) Product::singles()->sum('damaged_stock'),
            'late_returns' => $request->user()->can('disposals.view') ? \App\Models\DamagedDisposal::overdueCount() : 0,
            'late_return_days' => \App\Models\AppSetting::supplierReturnAlertDays(),
            // Draft milik pesanan batal bukan pengiriman yang menunggu:
            // termasuk dokumen yang batal setelah serah terima, yang kembali
            // ke draft dan disimpan selamanya sebagai jejak kartu stok.
            'outbound_pending' => Outbound::where('status', Outbound::STATUS_DRAFT)
                ->where('type', Outbound::TYPE_REGULAR)
                ->count(),
            'marketplace_pending' => Outbound::where('status', Outbound::STATUS_DRAFT)
                ->where('type', Outbound::TYPE_MARKETPLACE)
                ->notCancelled()
                ->count(),
        ] + $this->periodActivity($range);

        return view('admin.dashboard', [
            // Hanya tampilan baru: grafik 14 hari terakhir.
            ...(['trend' => $this->dailyTrend()]),
            'stats' => $stats,
            'range' => $range,
            'periodLabel' => $this->periodLabel($range),
            'waybills' => $this->waybillStages($range),
            'backlog' => $range->from
                ? ShipmentOrder::awaitingQc()->where('shipment_orders.created_at', '<', $range->from)->count()
                : 0,
            'lowStockProducts' => Product::lowStock()->where('is_active', true)->orderBy('stock')->take(6)->get(),
            'movements' => StockMovement::with('product')->latest('id')->take(8)->get(),
            'couriers' => $this->ordersPerCourier($range),
            'sla' => $this->shipSla($request),
            'expiry' => $this->expiry($request),
            'pendingOutbounds' => Outbound::with('items')
                ->where('status', Outbound::STATUS_DRAFT)
                ->notCancelled()
                ->latest('id')
                ->take(5)
                ->get(),
        ]);
    }

    /**
     * Modul Batch & Kedaluwarsa: batch berisi stok layak jual yang sudah atau
     * segera kedaluwarsa. Null bila modulnya mati atau pengguna tak berizin.
     *
     * @return array<string, mixed>|null
     */
    protected function expiry(Request $request): ?array
    {
        if (! app(\App\Lots\LotLedger::class)->enabled() || ! $request->user()->can('lots.view')) {
            return null;
        }

        $days = \App\Lots\LotLedger::nearExpiryDays();
        $today = now()->toDateString();
        $query = fn () => \App\Models\StockLot::query()->where('stock', '>', 0)->expiringWithin($days);
        // Satu kueri untuk kedua hitungan; daftar hanya dibaca bila ada isinya.
        $counts = $query()->toBase()
            ->selectRaw('SUM(CASE WHEN expiry_date <= ? THEN 1 ELSE 0 END) as expired, COUNT(*) as total', [$today])
            ->first();
        $expired = (int) ($counts->expired ?? 0);
        $total = (int) ($counts->total ?? 0);

        return [
            'days' => $days,
            'expired' => $expired,
            'near' => $total - $expired,
            'lots' => $total === 0 ? [] : $query()->with('product:id,sku,name,unit', 'warehouse:id,name')
                ->orderBy('expiry_date')->limit(6)->get()
                ->map(fn (\App\Models\StockLot $lot) => [
                    'id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'expiry_date' => $lot->expiry_date?->toDateString(),
                    'days_to_expiry' => $lot->daysToExpiry(),
                    'stock' => $lot->stock,
                    'product' => $lot->product?->only(['id', 'sku', 'name', 'unit']),
                    'warehouse' => \App\Models\Warehouse::isMulti() ? $lot->warehouse?->name : null,
                ]),
        ];
    }

    /**
     * Pengingat batas kirim (Otomatisasi: Pengingat Batas Kirim): resi
     * terbuka yang batasnya tinggal N jam atau sudah lewat. Null bila
     * otomatisasinya mati atau pengguna tidak melihat pesanan.
     *
     * @return array<string, mixed>|null
     */
    protected function shipSla(Request $request): ?array
    {
        if (module_setting(\App\Modules\Definitions\ShipSla::ENABLED) !== true || ! $request->user()->can('imports.view')) {
            return null;
        }

        $hours = ShipSlaNotifier::warnHours();
        $multi = \App\Models\Warehouse::isMulti();

        return [
            'hours' => $hours,
            'count' => ShipSlaNotifier::due($hours)->count(),
            'overdue' => ShipSlaNotifier::due($hours)->where('shipment_orders.ship_by', '<', now())->count(),
            'orders' => ShipSlaNotifier::due($hours)
                ->with('warehouse:id,name')
                ->orderBy('shipment_orders.ship_by')
                ->limit(8)
                ->get(['shipment_orders.id', 'shipment_orders.tracking_number', 'shipment_orders.order_number',
                    'shipment_orders.marketplace', 'shipment_orders.store_name', 'shipment_orders.ship_by', 'shipment_orders.warehouse_id'])
                ->map(fn (ShipmentOrder $order) => [
                    'id' => $order->id,
                    'tracking_number' => $order->tracking_number,
                    'order_number' => $order->order_number,
                    'store' => trim(($order->marketplace ?? '').' '.($order->store_name ?? '')),
                    'warehouse' => $multi ? $order->warehouse?->name : null,
                    'ship_by' => $order->ship_by,
                    'overdue' => $order->ship_by->isPast(),
                ])->all(),
        ];
    }

    /**
     * Barang masuk dan keluar selama periode, dalam dokumen dan unit.
     *
     * Unit dibaca dari kartu stok supaya sama dengan Laporan Stok: barang
     * keluar dihitung bersih dari paket yang batal setelah serah terima.
     *
     * @return array<string, int>
     */
    protected function periodActivity(DateRange $range): array
    {
        $units = DateRange::constrain(StockMovement::query(), 'created_at', $range->from, $range->to)
            ->where('bucket', StockMovement::BUCKET_GOOD)
            ->whereIn('reference_type', [Inbound::class, Outbound::class])
            ->selectRaw("COALESCE(SUM(CASE WHEN reference_type = ? AND type = 'in' THEN quantity ELSE 0 END), 0) as inbound_units", [Inbound::class])
            ->selectRaw("COALESCE(SUM(CASE WHEN reference_type = ? THEN (CASE WHEN type = 'out' THEN quantity ELSE -quantity END) ELSE 0 END), 0) as outbound_units", [Outbound::class])
            ->toBase()
            ->first();

        return [
            'inbound_docs' => DateRange::constrain(Inbound::where('status', Inbound::STATUS_POSTED), 'posted_at', $range->from, $range->to)->count(),
            'outbound_docs' => DateRange::constrain(Outbound::where('status', Outbound::STATUS_POSTED), 'posted_at', $range->from, $range->to)->count(),
            'inbound_units' => (int) ($units->inbound_units ?? 0),
            'outbound_units' => (int) ($units->outbound_units ?? 0),
        ];
    }

    /**
     * Unit masuk, unit terkirim, dan resi diunggah per hari selama 14 hari
     * terakhir, untuk grafik kecil di tampilan baru. Hitungannya sama dengan
     * periodActivity, hanya dipecah per hari.
     *
     * @return array<int, array{date: string, inbound: int, outbound: int, orders: int}>
     */
    protected function dailyTrend(): array
    {
        $start = Carbon::today()->subDays(13);

        $units = StockMovement::query()
            ->where('created_at', '>=', $start)
            ->where('bucket', StockMovement::BUCKET_GOOD)
            ->whereIn('reference_type', [Inbound::class, Outbound::class])
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw("COALESCE(SUM(CASE WHEN reference_type = ? AND type = 'in' THEN quantity ELSE 0 END), 0) as inbound_units", [Inbound::class])
            ->selectRaw("COALESCE(SUM(CASE WHEN reference_type = ? THEN (CASE WHEN type = 'out' THEN quantity ELSE -quantity END) ELSE 0 END), 0) as outbound_units", [Outbound::class])
            ->groupByRaw('DATE(created_at)')
            ->toBase()
            ->get()
            ->keyBy('day');

        $orders = ShipmentOrder::query()
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(created_at)')
            ->toBase()
            ->pluck('total', 'day');

        return collect(range(0, 13))->map(function (int $offset) use ($start, $units, $orders) {
            $day = $start->copy()->addDays($offset)->toDateString();

            return [
                'date' => $day,
                'inbound' => (int) ($units[$day]->inbound_units ?? 0),
                'outbound' => (int) ($units[$day]->outbound_units ?? 0),
                'orders' => (int) ($orders[$day] ?? 0),
            ];
        })->all();
    }

    protected function periodLabel(DateRange $range): string
    {
        if ($range->isAll()) {
            return 'semua tanggal';
        }

        if ($range->isToday()) {
            return 'hari ini';
        }

        $format = fn (?string $date) => $date ? Carbon::parse($date)->translatedFormat('d M Y') : '…';

        return $range->from === $range->to
            ? $format($range->from)
            : $format($range->from).' – '.$format($range->to);
    }

    /**
     * Jumlah resi pada tiap tahap alur gudang.
     *
     * @return array<string, int>
     */
    protected function waybillStages(DateRange $range): array
    {
        // Resi yang diunggah dalam periode, sama seperti tab di halaman Pesanan.
        $orders = fn () => ShipmentOrder::query()->dateBetween($range);

        return [
            ShipmentOrder::STAGE_AWAITING_QC => $orders()->awaitingQc()->count(),
            ShipmentOrder::STAGE_HANDOVER => $orders()->qualityChecked()->count(),
            ShipmentOrder::STAGE_SHIPPED => $orders()->shipped()->count(),
            ShipmentOrder::STAGE_CANCELLED => $orders()->cancelled()->count(),
        ];
    }

    /**
     * Jumlah pesanan hasil import per ekspedisi, beserta berapa yang sudah
     * benar-benar dikirim, supaya sisa pekerjaan per kurir terlihat.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    protected function ordersPerCourier(DateRange $range)
    {
        return ShipmentOrder::query()
            ->dateBetween($range)
            ->leftJoin('outbounds', function ($join) {
                $join->on('outbounds.shipment_order_id', '=', 'shipment_orders.id')
                    ->where('outbounds.status', Outbound::STATUS_POSTED);
            })
            ->selectRaw('shipment_orders.courier as courier')
            ->selectRaw('COUNT(DISTINCT shipment_orders.id) as total')
            ->selectRaw('COUNT(DISTINCT outbounds.id) as shipped')
            // Resi batal yang belum berangkat bukan pekerjaan yang menunggu.
            ->selectRaw('COUNT(DISTINCT CASE WHEN outbounds.id IS NULL AND shipment_orders.cancelled_at IS NOT NULL THEN shipment_orders.id END) as cancelled')
            ->groupBy('shipment_orders.courier')
            ->orderByDesc('total')
            ->get();
    }
}
