<?php

use App\Http\Controllers\Admin\ApprovalController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\AttendanceLeaveController;
use App\Http\Controllers\Admin\AttendanceReportController;
use App\Http\Controllers\Admin\AttendanceSettingController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\CartonController;
use App\Http\Controllers\Admin\Channels\ChannelAccountController;
use App\Http\Controllers\Admin\Channels\ChannelAllocationController;
use App\Http\Controllers\Admin\Channels\ChannelListingController;
use App\Http\Controllers\Admin\Channels\ChannelOrderController;
use App\Http\Controllers\Admin\Channels\ChannelPriceController;
use App\Http\Controllers\Admin\Channels\ChannelProfitController;
use App\Http\Controllers\Admin\Channels\ChannelReturnController;
use App\Http\Controllers\Admin\Channels\ChannelSyncLogController;
use App\Http\Controllers\Admin\Channels\ListingStudioController;
use App\Http\Controllers\Admin\Channels\SettlementController;
use App\Http\Controllers\Admin\ClaimController;
use App\Http\Controllers\Admin\Channels\ShopeeConnectController;
use App\Http\Controllers\Admin\Channels\TiktokShopConnectController;
use App\Http\Controllers\Admin\CourierReportController;
use App\Http\Controllers\Admin\DailyWaybillReportController;
use App\Http\Controllers\Admin\DamagedStockController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\InboundController;
use App\Http\Controllers\Admin\JobPositionController;
use App\Http\Controllers\Admin\MobileAppReleaseController;
use App\Http\Controllers\Admin\ModuleSettingController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\OutboundController;
use App\Http\Controllers\Admin\OutboundHandoverController;
use App\Http\Controllers\Admin\OutboundMarketplaceController;
use App\Http\Controllers\Admin\OutboundScanController;
use App\Http\Controllers\Admin\OwnerReportController;
use App\Http\Controllers\Admin\PackingListController;
use App\Http\Controllers\Admin\PickBatchController;
use App\Http\Controllers\Admin\PayrollComponentController;
use App\Http\Controllers\Admin\PayrollEmployeeController;
use App\Http\Controllers\Admin\PayrollRunController;
use App\Http\Controllers\Admin\PayrollTaxTableController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\Platform\BillingController as PlatformBillingController;
use App\Http\Controllers\Admin\Platform\MarketplaceCredentialController as PlatformMarketplaceCredentialController;
use App\Http\Controllers\Admin\Platform\OverviewController as PlatformOverviewController;
use App\Http\Controllers\Admin\Platform\PlanController as PlatformPlanController;
use App\Http\Controllers\Admin\Platform\TenantController as PlatformTenantController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductGroupController;
use App\Http\Controllers\Admin\ProductImportController;
use App\Http\Controllers\Admin\ProductLabelController;
use App\Http\Controllers\Admin\RestockReportController;
use App\Http\Controllers\Admin\ReturnMarketplaceController;
use App\Http\Controllers\Admin\ReturnReceiptController;
use App\Http\Controllers\Admin\ReturnScanController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\ShipmentOrderCancellationController;
use App\Http\Controllers\Admin\StockForecastController;
use App\Http\Controllers\Admin\ShipmentOrderDeadlineController;
use App\Http\Controllers\Admin\ShipmentOrderWarehouseController;
use App\Http\Controllers\Admin\ShipmentSkuMatchController;
use App\Http\Controllers\Admin\StockAdjustmentController;
use App\Http\Controllers\Admin\StockApiAllowedIpController;
use App\Http\Controllers\Admin\StockMovementController;
use App\Http\Controllers\Admin\StockOpnameController;
use App\Http\Controllers\Admin\StockOpnameStationController;
use App\Http\Controllers\Admin\StockReportController;
use App\Http\Controllers\Admin\StockTransferController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WarehouseController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\LocationMoveController;
use App\Http\Controllers\Admin\LotController;
use App\Http\Controllers\Admin\WorkShiftController;
use App\Http\Controllers\AppDownloadPageController;
use App\Http\Controllers\Attendance\IclockController;
use App\Http\Controllers\Frontend\AppShellController;
use App\Http\Controllers\Frontend\GlobalSearchController;
use App\Http\Controllers\Frontend\SessionController as FrontendSessionController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\ProfileController;
use App\Http\Middleware\ResolveTenantFromAttendanceDevice;
use App\Payroll\TaxDefaults;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Halaman depan publik: landing page Paketpas. Panel admin tetap di /admin.
Route::get('/', LandingPageController::class)->name('landing');

// Halaman unduh aplikasi Android untuk pemasangan pertama (tanpa login,
// dibuka dari browser HP atau lewat QR di Pengaturan > Aplikasi Android).
Route::get('unduh-aplikasi', AppDownloadPageController::class)
    ->middleware('throttle:60,1')
    ->name('app.download-page');

// Mesin fingerprint ZKTeco (protokol push iclock). Tanpa login: yang dilayani
// hanya nomor seri yang terdaftar di Lokasi & Mesin Absen.
Route::middleware(['throttle:iclock', ResolveTenantFromAttendanceDevice::class])->group(function () {
    Route::get('iclock/cdata', [IclockController::class, 'handshake']);
    Route::post('iclock/cdata', [IclockController::class, 'receive']);
    Route::get('iclock/getrequest', [IclockController::class, 'getrequest']);
    Route::post('iclock/devicecmd', [IclockController::class, 'devicecmd']);
});

// PDF PO untuk pemasok, dari tautan WhatsApp bertanda tangan (tanpa login).
Route::get('po/{tenant}/{purchaseOrder}', \App\Http\Controllers\SharedPurchaseOrderController::class)
    ->whereNumber(['tenant', 'purchaseOrder'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('purchase-orders.shared');

// Isi QR koli: dibuka dari kamera HP, lalu diarahkan ke halaman kolinya.
Route::middleware('auth')->get('k/{code}', [CartonController::class, 'scan'])->name('cartons.scan');

Route::middleware('auth')
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        // Data awal tampilan Next.js (/app): pengguna, izin, dan menu.
        Route::get('frontend/session', FrontendSessionController::class)->name('frontend.session');
        // Cari data dari pencarian cepat (Ctrl K): pesanan, barang, dokumen, pemasok, karyawan.
        Route::get('frontend/search', GlobalSearchController::class)->name('frontend.search');

        // Operasional gudang
        Route::get('products/export', [ProductController::class, 'export'])->name('products.export');
        Route::get('products/import', [ProductImportController::class, 'create'])->name('products.import');
        Route::post('products/import', [ProductImportController::class, 'store'])->name('products.import.store');
        Route::get('products/import/template', [ProductImportController::class, 'template'])->name('products.import.template');
        Route::get('products/labels', [ProductLabelController::class, 'create'])->name('products.labels');
        Route::post('products/labels/pdf', [ProductLabelController::class, 'pdf'])->name('products.labels.pdf');
        Route::patch('products/bulk/min-stock', [ProductController::class, 'bulkMinStock'])->name('products.bulk.min-stock');
        Route::post('products/variants', [ProductGroupController::class, 'store'])->name('products.groups.store');
        Route::get('products/variants/{product_group}', [ProductGroupController::class, 'show'])->name('products.groups.show');
        Route::get('products/variants/{product_group}/edit', [ProductGroupController::class, 'edit'])->name('products.groups.edit');
        Route::put('products/variants/{product_group}', [ProductGroupController::class, 'update'])->name('products.groups.update');
        Route::delete('products/variants/{product_group}', [ProductGroupController::class, 'destroy'])->name('products.groups.destroy');
        Route::post('products/variants/{product_group}/variants', [ProductGroupController::class, 'addVariants'])->name('products.groups.variants.store');
        Route::post('products/variants/{product_group}/attach', [ProductGroupController::class, 'attach'])->name('products.groups.attach');
        Route::delete('products/variants/{product_group}/variants/{product}', [ProductGroupController::class, 'detach'])->name('products.groups.detach');
        Route::resource('products', ProductController::class);
        // Barang bervarian dikelola dari halaman Barang. URL lama menu
        // Produk Varian diarahkan ke sana.
        Route::get('product-groups', fn () => redirect()->route('admin.products.index', ['type' => 'variant']));
        Route::get('product-groups/create', fn () => redirect()->route('admin.products.create', ['type' => 'variant']));
        Route::get('product-groups/{id}', fn (int $id) => redirect()->route('admin.products.groups.show', $id))->whereNumber('id');
        Route::get('product-groups/{id}/edit', fn (int $id) => redirect()->route('admin.products.groups.edit', $id))->whereNumber('id');

        Route::get('movements/export', [StockMovementController::class, 'export'])->name('movements.export');
        Route::get('movements', [StockMovementController::class, 'index'])->name('movements.index');

        Route::get('reports/ringkasan-bisnis/export', [OwnerReportController::class, 'export'])->name('reports.owner.export');
        Route::get('reports/ringkasan-bisnis', [OwnerReportController::class, 'index'])->name('reports.owner');
        Route::get('reports/owner', fn () => redirect()->route('admin.reports.owner', request()->query()));
        Route::post('reports/ringkasan-bisnis/potongan', [OwnerReportController::class, 'fees'])->name('reports.owner.fees');
        Route::get('reports/stock/export', [StockReportController::class, 'export'])->name('reports.stock.export');
        Route::get('reports/stock', [StockReportController::class, 'index'])->name('reports.stock');
        Route::get('reports/restock/export', [RestockReportController::class, 'export'])->name('reports.restock.export');
        Route::get('reports/restock', [RestockReportController::class, 'index'])->name('reports.restock');
        Route::middleware('module:stock_forecast')->group(function () {
            Route::get('reports/forecast', [StockForecastController::class, 'index'])->name('reports.forecast');
            Route::get('reports/forecast/export', [StockForecastController::class, 'export'])->name('reports.forecast.export');
            Route::post('reports/forecast/draft-po', [StockForecastController::class, 'draftPurchaseOrders'])->name('reports.forecast.draft-po');
        });

        Route::get('inbounds/export', [InboundController::class, 'export'])->name('inbounds.export');
        Route::post('inbounds/{inbound}/submit', [InboundController::class, 'submit'])->name('inbounds.submit');
        Route::post('inbounds/{inbound}/approve', [InboundController::class, 'approve'])->name('inbounds.approve');
        Route::post('inbounds/{inbound}/withdraw', [InboundController::class, 'withdraw'])->name('inbounds.withdraw');
        Route::resource('inbounds', InboundController::class);

        // Koli: hasil scan QR koli, buka/tutup koli, cetak label koli.
        Route::get('cartons/labels/pdf', [CartonController::class, 'labels'])->name('cartons.labels.pdf');
        Route::get('cartons', [CartonController::class, 'index'])->name('cartons.index');
        Route::get('cartons/{carton}', [CartonController::class, 'show'])->whereNumber('carton')->name('cartons.show');
        Route::post('cartons/{carton}/open', [CartonController::class, 'open'])->whereNumber('carton')->name('cartons.open');
        Route::post('cartons/{carton}/reseal', [CartonController::class, 'reseal'])->whereNumber('carton')->name('cartons.reseal');

        Route::get('outbounds/export', [OutboundController::class, 'export'])->name('outbounds.export');
        Route::get('outbounds/handover/export', [OutboundHandoverController::class, 'export'])->name('outbounds.handover.export');
        Route::get('outbounds/marketplace', [OutboundMarketplaceController::class, 'create'])->name('outbounds.marketplace');
        Route::post('outbounds/marketplace', [OutboundMarketplaceController::class, 'store'])->name('outbounds.marketplace.store');
        Route::get('outbounds/handover', [OutboundHandoverController::class, 'index'])->name('outbounds.handover');
        Route::post('outbounds/handover', [OutboundHandoverController::class, 'process'])->name('outbounds.handover.process');
        Route::post('outbounds/handover/scan', [OutboundHandoverController::class, 'scan'])->name('outbounds.handover.scan');
        // Alamat lama halaman ini, dulu bernama "Siap Dikirim".
        Route::get('outbounds/ready', [OutboundHandoverController::class, 'legacy'])->name('outbounds.handover.legacy');
        Route::get('outbounds/{outbound}/scan', [OutboundScanController::class, 'show'])->name('outbounds.scan');
        Route::post('outbounds/{outbound}/scan/resi', [OutboundScanController::class, 'resi'])->name('outbounds.scan.resi');
        Route::post('outbounds/{outbound}/scan/item', [OutboundScanController::class, 'item'])->name('outbounds.scan.item');
        Route::post('outbounds/{outbound}/scan/damaged', [OutboundScanController::class, 'damaged'])->name('outbounds.scan.damaged');
        Route::post('outbounds/{outbound}/scan/reset', [OutboundScanController::class, 'reset'])->name('outbounds.scan.reset');
        Route::post('outbounds/{outbound}/submit', [OutboundController::class, 'submit'])->name('outbounds.submit');
        Route::post('outbounds/{outbound}/approve', [OutboundController::class, 'approve'])->name('outbounds.approve');
        Route::post('outbounds/{outbound}/withdraw', [OutboundController::class, 'withdraw'])->name('outbounds.withdraw');
        Route::resource('outbounds', OutboundController::class);

        Route::get('returns/export', [ReturnReceiptController::class, 'export'])->name('returns.export');
        Route::get('returns/marketplace', [ReturnMarketplaceController::class, 'create'])->name('returns.marketplace');
        Route::post('returns/marketplace', [ReturnMarketplaceController::class, 'store'])->name('returns.marketplace.store');
        Route::post('returns/marketplace/manual', [ReturnMarketplaceController::class, 'manual'])->name('returns.marketplace.manual');
        Route::post('returns/marketplace/lookup', [ReturnMarketplaceController::class, 'lookupItem'])->name('returns.marketplace.lookup');
        Route::post('returns/marketplace/{return}/item', [ReturnMarketplaceController::class, 'addItem'])->name('returns.marketplace.item');
        Route::delete('returns/marketplace/{return}/item/{item}', [ReturnMarketplaceController::class, 'removeItem'])->name('returns.marketplace.item.remove');
        Route::post('returns/marketplace/foreign', [ReturnMarketplaceController::class, 'addForeign'])->name('returns.marketplace.foreign');
        Route::delete('returns/marketplace/{return}/foreign/{foreign}', [ReturnMarketplaceController::class, 'removeForeign'])->name('returns.marketplace.foreign.remove');
        Route::get('returns/foreign/{foreign}/photo', [ReturnReceiptController::class, 'foreignPhoto'])->name('returns.foreign.photo');
        Route::put('returns/{return}/foreign-followup', [ReturnReceiptController::class, 'foreignFollowup'])->name('returns.foreign.followup');
        Route::post('returns/marketplace/{return}/finish', [ReturnMarketplaceController::class, 'finish'])->name('returns.marketplace.finish');
        Route::get('returns/{return}/scan', [ReturnScanController::class, 'show'])->name('returns.scan');
        Route::post('returns/{return}/scan/resi', [ReturnScanController::class, 'resi'])->name('returns.scan.resi');
        Route::post('returns/{return}/scan/reset', [ReturnScanController::class, 'reset'])->name('returns.scan.reset');
        Route::post('returns/{return}/submit', [ReturnReceiptController::class, 'submit'])->name('returns.submit');
        Route::post('returns/{return}/approve', [ReturnReceiptController::class, 'approve'])->name('returns.approve');
        Route::post('returns/{return}/withdraw', [ReturnReceiptController::class, 'withdraw'])->name('returns.withdraw');
        Route::resource('returns', ReturnReceiptController::class)->parameters(['returns' => 'return']);

        Route::get('adjustments/export', [StockAdjustmentController::class, 'export'])->name('adjustments.export');
        Route::post('adjustments/{adjustment}/submit', [StockAdjustmentController::class, 'submit'])->name('adjustments.submit');
        Route::post('adjustments/{adjustment}/approve', [StockAdjustmentController::class, 'approve'])->name('adjustments.approve');
        Route::post('adjustments/{adjustment}/withdraw', [StockAdjustmentController::class, 'withdraw'])->name('adjustments.withdraw');
        Route::resource('adjustments', StockAdjustmentController::class);

        Route::get('disposals/export', [DamagedStockController::class, 'export'])->name('disposals.export');
        Route::post('disposals/return-settings', [DamagedStockController::class, 'saveReturnSettings'])->name('disposals.return-settings');
        Route::get('disposals/{disposal}/surat-jalan', [DamagedStockController::class, 'deliveryNote'])->name('disposals.delivery-note');
        Route::post('disposals/{disposal}/cancel-return', [DamagedStockController::class, 'cancelReturn'])->name('disposals.cancel-return');
        Route::post('disposals/{disposal}/submit', [DamagedStockController::class, 'submit'])->name('disposals.submit');
        Route::post('disposals/{disposal}/approve', [DamagedStockController::class, 'approve'])->name('disposals.approve');
        Route::post('disposals/{disposal}/withdraw', [DamagedStockController::class, 'withdraw'])->name('disposals.withdraw');
        Route::post('disposals/{disposal}/ship', [DamagedStockController::class, 'ship'])->name('disposals.ship');
        Route::post('disposals/{disposal}/replace', [DamagedStockController::class, 'replace'])->name('disposals.replace');
        Route::post('disposals/{disposal}/reject-return', [DamagedStockController::class, 'reject'])->name('disposals.reject-return');
        Route::resource('disposals', DamagedStockController::class)->except(['edit', 'update']);

        Route::get('opnames/{opname}/export', [StockOpnameController::class, 'export'])->name('opnames.export');
        Route::get('opnames/{opname}/station', [StockOpnameStationController::class, 'show'])->name('opnames.station');
        Route::get('opnames/{opname}/station/progress', [StockOpnameStationController::class, 'progress'])->name('opnames.station.progress');
        Route::post('opnames/{opname}/station/lookup', [StockOpnameStationController::class, 'lookup'])->name('opnames.station.lookup');
        Route::post('opnames/{opname}/station/count', [StockOpnameStationController::class, 'count'])->name('opnames.station.count');
        Route::post('opnames/{opname}/count', [StockOpnameController::class, 'count'])->name('opnames.count');
        Route::post('opnames/{opname}/submit', [StockOpnameController::class, 'submit'])->name('opnames.submit');
        Route::post('opnames/{opname}/approve', [StockOpnameController::class, 'approve'])->name('opnames.approve');
        Route::post('opnames/{opname}/withdraw', [StockOpnameController::class, 'withdraw'])->name('opnames.withdraw');
        Route::resource('opnames', StockOpnameController::class)->except(['edit', 'update']);

        Route::resource('suppliers', SupplierController::class);

        // Multi gudang (modul berbayar)
        Route::middleware('module:multi_warehouse')->group(function () {
            Route::post('warehouses/{warehouse}/default', [WarehouseController::class, 'makeDefault'])->name('warehouses.default');
            Route::resource('warehouses', WarehouseController::class)->only(['index', 'show', 'store', 'update']);
            Route::get('transfers/carton', [StockTransferController::class, 'carton'])->name('transfers.carton');
            Route::post('transfers/{transfer}/post', [StockTransferController::class, 'post'])->name('transfers.post');
            Route::resource('transfers', StockTransferController::class);
        });

        // Lokasi rak (modul berbayar). Lihat docs/LOKASI-RAK.md.
        Route::middleware('module:bin_locations')->group(function () {
            Route::get('locations/lookup', [LocationController::class, 'lookup'])->name('locations.lookup');
            Route::get('locations/export', [LocationController::class, 'export'])->name('locations.export');
            Route::get('locations/labels/pdf', [LocationController::class, 'labels'])->name('locations.labels');
            Route::post('locations/bulk', [LocationController::class, 'bulk'])->name('locations.bulk');
            Route::resource('locations', LocationController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
            Route::get('location-moves/stock', [LocationMoveController::class, 'stock'])->name('location-moves.stock');
            Route::resource('location-moves', LocationMoveController::class)->only(['index', 'create', 'store', 'show']);
        });

        // Picking gelombang (modul berbayar). Lihat docs/PICKING-GELOMBANG.md.
        Route::middleware('module:batch_picking')->group(function () {
            Route::get('pick-batches', [PickBatchController::class, 'index'])->name('pick-batches.index');
            Route::get('pick-batches/create', [PickBatchController::class, 'create'])->name('pick-batches.create');
            Route::post('pick-batches', [PickBatchController::class, 'store'])->name('pick-batches.store');
            Route::get('pick-batches/{pickBatch}', [PickBatchController::class, 'show'])->whereNumber('pickBatch')->name('pick-batches.show');
            Route::get('pick-batches/{pickBatch}/pick', [PickBatchController::class, 'pick'])->whereNumber('pickBatch')->name('pick-batches.pick');
            Route::post('pick-batches/{pickBatch}/pick/scan', [PickBatchController::class, 'scanPick'])->whereNumber('pickBatch')->name('pick-batches.pick.scan');
            Route::post('pick-batches/{pickBatch}/pick/items/{item}/short', [PickBatchController::class, 'short'])->whereNumber(['pickBatch', 'item'])->name('pick-batches.pick.short');
            Route::post('pick-batches/{pickBatch}/pick/items/{item}/reset', [PickBatchController::class, 'resetItem'])->whereNumber(['pickBatch', 'item'])->name('pick-batches.pick.reset');
            Route::post('pick-batches/{pickBatch}/pick/finish', [PickBatchController::class, 'finishPicking'])->whereNumber('pickBatch')->name('pick-batches.pick.finish');
            Route::get('pick-batches/{pickBatch}/sort', [PickBatchController::class, 'sort'])->whereNumber('pickBatch')->name('pick-batches.sort');
            Route::post('pick-batches/{pickBatch}/sort/scan', [PickBatchController::class, 'scanSort'])->whereNumber('pickBatch')->name('pick-batches.sort.scan');
            Route::post('pick-batches/{pickBatch}/finish', [PickBatchController::class, 'finish'])->whereNumber('pickBatch')->name('pick-batches.finish');
            Route::post('pick-batches/{pickBatch}/cancel', [PickBatchController::class, 'cancel'])->whereNumber('pickBatch')->name('pick-batches.cancel');
        });

        // Batch & kedaluwarsa (modul berbayar). Lihat docs/BATCH-KEDALUWARSA.md.
        Route::middleware('module:lot_tracking')->group(function () {
            Route::get('lots/export', [LotController::class, 'export'])->name('lots.export');
            Route::resource('lots', LotController::class)->only(['index', 'show', 'update']);
        });

        // Persetujuan dokumen
        Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::post('approvals/{type}/{id}/approve', [ApprovalController::class, 'approve'])->name('approvals.approve');
        Route::post('approvals/{type}/{id}/reject', [ApprovalController::class, 'reject'])->name('approvals.reject');

        // Pesanan marketplace dari toko yang terhubung
        Route::get('orders/export', [OrderController::class, 'export'])->name('orders.export');
        Route::get('orders/unknown-skus/export', [OrderController::class, 'exportUnknownSkus'])->name('orders.unknown-skus.export');
        Route::put('orders/{order}/deadline', [ShipmentOrderDeadlineController::class, 'update'])->name('orders.deadline');
        Route::delete('orders/{order}/deadline', [ShipmentOrderDeadlineController::class, 'destroy'])->name('orders.deadline.reset');
        Route::put('orders/{order}/warehouse', [ShipmentOrderWarehouseController::class, 'update'])->name('orders.warehouse');
        Route::post('orders/warehouse', [ShipmentOrderWarehouseController::class, 'bulk'])->name('orders.warehouse.bulk');
        Route::get('orders/lookup', [OrderController::class, 'lookup'])->name('orders.lookup');
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/packing-list/excel', [PackingListController::class, 'excel'])->name('orders.packing.excel');
        Route::get('orders/packing-list/pdf', [PackingListController::class, 'pdf'])->name('orders.packing.pdf');
        Route::get('orders/packing-list', [PackingListController::class, 'index'])->name('orders.packing');
        // Status Resi sudah digabung ke Pesanan; alamat lamanya tetap jalan.
        Route::get('imports/status', fn (Request $request) => redirect()->route('admin.orders.index', $request->query(), 301))->name('imports.status');
        Route::get('imports/daily/export', [DailyWaybillReportController::class, 'export'])->name('imports.daily.export');
        Route::get('imports/daily', [DailyWaybillReportController::class, 'index'])->name('imports.daily');
        Route::get('imports/couriers/export', [CourierReportController::class, 'export'])->name('imports.couriers.export');
        Route::get('imports/couriers', CourierReportController::class)->name('imports.couriers');
        Route::post('imports/rematch', [ShipmentSkuMatchController::class, 'all'])->name('imports.rematch');
        Route::post('imports/orders/{order}/rematch', [ShipmentSkuMatchController::class, 'order'])->name('imports.orders.rematch');
        Route::post('imports/orders/{order}/cancel', [ShipmentOrderCancellationController::class, 'store'])->name('imports.orders.cancel');
        Route::delete('imports/orders/{order}/cancel', [ShipmentOrderCancellationController::class, 'destroy'])->name('imports.orders.restore');

        // Manajemen akses
        Route::get('permissions', [PermissionController::class, 'index'])->name('permissions.index');
        Route::put('permissions', [PermissionController::class, 'update'])->name('permissions.update');

        Route::get('mobile-app', [MobileAppReleaseController::class, 'index'])->name('mobile-app.index');
        Route::post('mobile-app', [MobileAppReleaseController::class, 'store'])->name('mobile-app.store');
        Route::put('mobile-app/{release}', [MobileAppReleaseController::class, 'update'])->name('mobile-app.update');
        Route::delete('mobile-app/{release}', [MobileAppReleaseController::class, 'destroy'])->name('mobile-app.destroy');
        Route::get('mobile-app/{release}/download', [MobileAppReleaseController::class, 'download'])->name('mobile-app.download');

        // Khusus admin platform (lintas klien)
        Route::get('platform/overview', [PlatformOverviewController::class, 'index'])->name('platform.overview');
        Route::get('platform/tenants', [PlatformTenantController::class, 'index'])->name('platform.tenants.index');
        Route::get('platform/tenants/{tenant}', [PlatformTenantController::class, 'show'])->whereNumber('tenant')->name('platform.tenants.show');
        Route::put('platform/tenants/{tenant}/profile', [PlatformTenantController::class, 'updateProfile'])->whereNumber('tenant')->name('platform.tenants.profile');
        Route::post('platform/tenants', [PlatformTenantController::class, 'store'])->name('platform.tenants.store');
        Route::put('platform/tenants/{tenant}', [PlatformTenantController::class, 'update'])->name('platform.tenants.update');
        Route::post('platform/tenants/{tenant}/stock-api-token', [PlatformTenantController::class, 'rotateStockApiToken'])->name('platform.tenants.stock-api-token');

        Route::get('platform/plans', [PlatformPlanController::class, 'index'])->name('platform.plans.index');
        Route::post('platform/plans', [PlatformPlanController::class, 'store'])->name('platform.plans.store');
        Route::put('platform/plans/{plan}', [PlatformPlanController::class, 'update'])->name('platform.plans.update');
        Route::get('platform/billing', [PlatformBillingController::class, 'index'])->name('platform.billing.index');
        Route::post('platform/billing/{tenant}/trial', [PlatformBillingController::class, 'startTrial'])->name('platform.billing.trial');
        Route::put('platform/billing/{tenant}/plan', [PlatformBillingController::class, 'changePlan'])->name('platform.billing.plan');
        Route::post('platform/billing/{tenant}/cancel', [PlatformBillingController::class, 'cancel'])->name('platform.billing.cancel');
        Route::post('platform/billing/{tenant}/reactivate', [PlatformBillingController::class, 'reactivate'])->name('platform.billing.reactivate');
        Route::post('platform/billing/{tenant}/one-time-invoice', [PlatformBillingController::class, 'oneTimeInvoice'])->name('platform.billing.one-time-invoice');
        Route::post('platform/billing/payments/{payment}/confirm', [PlatformBillingController::class, 'confirmPayment'])->whereNumber('payment')->name('platform.billing.payments.confirm');
        Route::post('platform/billing/payments/{payment}/reject', [PlatformBillingController::class, 'rejectPayment'])->whereNumber('payment')->name('platform.billing.payments.reject');
        Route::post('platform/billing/invoices/{invoice}/record', [PlatformBillingController::class, 'recordPayment'])->whereNumber('invoice')->name('platform.billing.invoices.record');
        Route::post('platform/billing/invoices/{invoice}/void', [PlatformBillingController::class, 'voidInvoice'])->whereNumber('invoice')->name('platform.billing.invoices.void');
        Route::get('platform/billing/invoices/{invoice}/pdf', [PlatformBillingController::class, 'invoicePdf'])->whereNumber('invoice')->name('platform.billing.invoices.pdf');

        Route::get('platform/marketplace-credentials', [PlatformMarketplaceCredentialController::class, 'index'])->name('platform.marketplace-credentials.index');
        Route::put('platform/marketplace-credentials/{channel}', [PlatformMarketplaceCredentialController::class, 'update'])
            ->whereIn('channel', ['shopee', 'tiktok_shop'])->name('platform.marketplace-credentials.update');

        // Langganan milik klien sendiri
        Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
        Route::get('billing/invoices/{invoice}/pdf', [BillingController::class, 'invoice'])->name('billing.invoices.pdf');
        Route::post('billing/invoices/{invoice}/pay', [BillingController::class, 'pay'])->name('billing.invoices.pay');

        // Hubungkan toko marketplace (otorisasi di situs marketplace).
        Route::get('channels/shopee/connect', [ShopeeConnectController::class, 'redirect'])->name('channels.shopee.connect');
        Route::get('channels/shopee/callback', [ShopeeConnectController::class, 'callback'])->name('channels.shopee.callback');
        Route::get('channels/tiktok-shop/connect', [TiktokShopConnectController::class, 'redirect'])->name('channels.tiktok_shop.connect');
        Route::get('channels/tiktok-shop/callback', [TiktokShopConnectController::class, 'callback'])->name('channels.tiktok_shop.callback');

        // Toko marketplace klien: daftar, pemetaan SKU, retur, riwayat sinkron.
        Route::get('channels', [ChannelAccountController::class, 'index'])->name('channels.index');
        Route::put('channels/{account}', [ChannelAccountController::class, 'update'])->whereNumber('account')->name('channels.update');
        Route::get('channels/listings', [ChannelListingController::class, 'index'])->name('channels.listings.index');
        Route::get('channels/listings/missing', [ChannelListingController::class, 'missing'])->name('channels.listings.missing');
        Route::post('channels/listings/auto-match', [ChannelListingController::class, 'autoMatch'])->name('channels.listings.auto-match');
        Route::put('channels/listings/{listing}', [ChannelListingController::class, 'update'])->name('channels.listings.update');
        Route::delete('channels/listings/{listing}/manual', [ChannelListingController::class, 'reset'])->name('channels.listings.reset');
        Route::get('channels/prices', [ChannelPriceController::class, 'index'])->name('channels.prices.index');
        Route::put('channels/prices/base', [ChannelPriceController::class, 'updateBase'])->name('channels.prices.base');
        Route::put('channels/prices/{account}/overrides', [ChannelPriceController::class, 'updateOverrides'])->whereNumber('account')->name('channels.prices.overrides');
        Route::put('channels/prices/{account}/push', [ChannelPriceController::class, 'updatePush'])->whereNumber('account')->name('channels.prices.push');
        Route::put('channels/prices/rules', [ChannelPriceController::class, 'updateRule'])->name('channels.prices.rules.update');
        Route::delete('channels/prices/rules', [ChannelPriceController::class, 'destroyRule'])->name('channels.prices.rules.destroy');
        Route::get('channels/allocations', [ChannelAllocationController::class, 'index'])->name('channels.allocations.index');
        Route::put('channels/allocations/remainder', [ChannelAllocationController::class, 'updateRemainder'])->name('channels.allocations.remainder');
        Route::put('channels/allocations/accounts/{account}', [ChannelAllocationController::class, 'updateAccount'])->whereNumber('account')->name('channels.allocations.account');
        Route::post('channels/allocations/overrides', [ChannelAllocationController::class, 'storeOverride'])->name('channels.allocations.overrides.store');
        Route::delete('channels/allocations/overrides/{allocation}', [ChannelAllocationController::class, 'destroyOverride'])->whereNumber('allocation')->name('channels.allocations.overrides.destroy');
        Route::get('channels/profit', [ChannelProfitController::class, 'index'])->name('channels.profit.index');
        Route::get('channels/profit/export', [ChannelProfitController::class, 'export'])->name('channels.profit.export');
        Route::get('channels/profit/{order}', [ChannelProfitController::class, 'show'])->whereNumber('order')->name('channels.profit.show');
        Route::put('channels/profit/{order}', [ChannelProfitController::class, 'update'])->whereNumber('order')->name('channels.profit.update');
        Route::get('channels/returns', [ChannelReturnController::class, 'index'])->name('channels.returns.index');
        Route::get('channels/orders', [ChannelOrderController::class, 'index'])->name('channels.orders.index');
        Route::post('channels/orders/ship', [ChannelOrderController::class, 'shipMany'])->name('channels.orders.ship-many');
        Route::post('channels/orders/labels', [ChannelOrderController::class, 'labels'])->name('channels.orders.labels');
        Route::post('channels/orders/{channelOrder}/ship', [ChannelOrderController::class, 'ship'])->name('channels.orders.ship');
        Route::get('channels/orders/{channelOrder}/label', [ChannelOrderController::class, 'label'])->name('channels.orders.label');
        Route::post('channels/returns/retry', [ChannelReturnController::class, 'retry'])->name('channels.returns.retry');
        Route::get('channels/logs', [ChannelSyncLogController::class, 'index'])->name('channels.logs.index');

        Route::middleware('module:listing_studio')->group(function () {
            Route::get('channels/studio', [ListingStudioController::class, 'index'])->name('channels.studio.index');
            Route::get('channels/studio/sources', [ListingStudioController::class, 'sources'])->name('channels.studio.sources');
            Route::post('channels/studio/prepare', [ListingStudioController::class, 'prepare'])->name('channels.studio.prepare');
            Route::get('channels/studio/categories', [ListingStudioController::class, 'categories'])->name('channels.studio.categories');
            Route::get('channels/studio/attributes', [ListingStudioController::class, 'attributes'])->name('channels.studio.attributes');
            Route::put('channels/studio/category-maps', [ListingStudioController::class, 'saveMap'])->name('channels.studio.maps');
            Route::post('channels/studio/batches', [ListingStudioController::class, 'store'])->name('channels.studio.store');
            Route::get('channels/studio/batches/{batch}', [ListingStudioController::class, 'show'])->whereNumber('batch')->name('channels.studio.show');
            Route::post('channels/studio/batches/{batch}/retry', [ListingStudioController::class, 'retry'])->whereNumber('batch')->name('channels.studio.retry');
            Route::get('channels/studio/updates', [ListingStudioController::class, 'updates'])->name('channels.studio.updates');
            Route::post('channels/studio/updates', [ListingStudioController::class, 'storeUpdates'])->name('channels.studio.updates.store');
        });

        Route::middleware('module:marketplace_claims')->group(function () {
            Route::get('claims', [ClaimController::class, 'index'])->name('claims.index');
            Route::get('claims/export', [ClaimController::class, 'export'])->name('claims.export');
            Route::get('claims/prefill', [ClaimController::class, 'prefill'])->name('claims.prefill');
            Route::post('claims', [ClaimController::class, 'store'])->name('claims.store');
            Route::get('claims/{claim}', [ClaimController::class, 'show'])->whereNumber('claim')->name('claims.show');
            Route::put('claims/{claim}', [ClaimController::class, 'update'])->whereNumber('claim')->name('claims.update');
            Route::delete('claims/{claim}', [ClaimController::class, 'destroy'])->whereNumber('claim')->name('claims.destroy');
            Route::put('claims/{claim}/status', [ClaimController::class, 'status'])->whereNumber('claim')->name('claims.status');
            Route::post('claims/{claim}/attachments', [ClaimController::class, 'storeAttachments'])->whereNumber('claim')->name('claims.attachments.store');
            Route::get('claims/{claim}/attachments/{attachment}', [ClaimController::class, 'attachment'])->whereNumber(['claim', 'attachment'])->name('claims.attachments.show');
            Route::delete('claims/{claim}/attachments/{attachment}', [ClaimController::class, 'destroyAttachment'])->whereNumber(['claim', 'attachment'])->name('claims.attachments.destroy');
        });

        Route::middleware('module:settlement_recon')->group(function () {
            Route::get('channels/settlements', [SettlementController::class, 'index'])->name('channels.settlements.index');
            Route::get('channels/settlements/export', [SettlementController::class, 'export'])->name('channels.settlements.export');
            Route::post('channels/settlements/pull', [SettlementController::class, 'pull'])->name('channels.settlements.pull');
            Route::put('channels/settlements/{order}', [SettlementController::class, 'resolve'])->whereNumber('order')->name('channels.settlements.resolve');
        });

        Route::get('stock-api-access', [StockApiAllowedIpController::class, 'index'])->name('stock-api-access.index');
        Route::post('stock-api-access', [StockApiAllowedIpController::class, 'store'])->name('stock-api-access.store');
        Route::put('stock-api-access/{stockApiAllowedIp}', [StockApiAllowedIpController::class, 'update'])->name('stock-api-access.update');
        Route::delete('stock-api-access/{stockApiAllowedIp}', [StockApiAllowedIpController::class, 'destroy'])->name('stock-api-access.destroy');

        // Absensi & Karyawan: modul berbayar, hanya terbuka bila paket
        // langganan klien menyertakannya (docs/BILLING.md, "Modul per paket").
        Route::middleware('module:attendance')->group(function () {
            Route::get('attendance/export', [AttendanceController::class, 'export'])->name('attendance.export');
            Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
            Route::get('attendance/employees/{employee}', [AttendanceController::class, 'employee'])->name('attendance.employee');
            Route::get('attendance/punches/{punch}/selfie', [AttendanceController::class, 'selfie'])->name('attendance.selfie');
            Route::get('attendance/report/export', [AttendanceReportController::class, 'export'])->name('attendance.report.export');
            Route::get('attendance/report', [AttendanceReportController::class, 'index'])->name('attendance.report');
            Route::get('attendance-leaves/{attendance_leave}/attachment', [AttendanceLeaveController::class, 'attachment'])->name('attendance-leaves.attachment');
            Route::resource('attendance-leaves', AttendanceLeaveController::class)->except('show')
                ->parameters(['attendance-leaves' => 'attendance_leave']);
            Route::resource('employees', EmployeeController::class)->except('show');
            Route::resource('job-positions', JobPositionController::class)->except('show');
            Route::get('work-shifts', [WorkShiftController::class, 'index'])->name('work-shifts.index');
            Route::get('work-shifts/create', [WorkShiftController::class, 'create'])->name('work-shifts.create');
            Route::post('work-shifts', [WorkShiftController::class, 'store'])->name('work-shifts.store');
            Route::get('work-shifts/{work_shift}/edit', [WorkShiftController::class, 'edit'])->name('work-shifts.edit');
            Route::put('work-shifts/{work_shift}', [WorkShiftController::class, 'update'])->name('work-shifts.update');
            Route::delete('work-shifts/{work_shift}', [WorkShiftController::class, 'destroy'])->name('work-shifts.destroy');
            Route::post('holidays', [WorkShiftController::class, 'storeHoliday'])->name('holidays.store');
            Route::delete('holidays/{holiday}', [WorkShiftController::class, 'destroyHoliday'])->name('holidays.destroy');
            Route::get('attendance-settings', [AttendanceSettingController::class, 'index'])->name('attendance-settings.index');
            Route::put('attendance-settings', [AttendanceSettingController::class, 'update'])->name('attendance-settings.update');
            Route::post('attendance-settings/locations', [AttendanceSettingController::class, 'storeLocation'])->name('attendance-settings.locations.store');
            Route::put('attendance-settings/locations/{location}', [AttendanceSettingController::class, 'updateLocation'])->name('attendance-settings.locations.update');
            Route::delete('attendance-settings/locations/{location}', [AttendanceSettingController::class, 'destroyLocation'])->name('attendance-settings.locations.destroy');
            Route::post('attendance-settings/devices', [AttendanceSettingController::class, 'storeDevice'])->name('attendance-settings.devices.store');
            Route::put('attendance-settings/devices/{device}', [AttendanceSettingController::class, 'updateDevice'])->name('attendance-settings.devices.update');
            Route::delete('attendance-settings/devices/{device}', [AttendanceSettingController::class, 'destroyDevice'])->name('attendance-settings.devices.destroy');

            // HRIS: jadwal shift, pengajuan & persetujuan, cuti, lembur, koreksi absen (docs/HRIS.md).
            Route::get('schedules', [\App\Http\Controllers\Admin\ScheduleController::class, 'index'])->name('schedules.index');
            Route::put('schedules', [\App\Http\Controllers\Admin\ScheduleController::class, 'update'])->name('schedules.update');
            Route::post('schedules/pattern', [\App\Http\Controllers\Admin\ScheduleController::class, 'applyPattern'])->name('schedules.pattern');
            Route::get('shift-patterns', [\App\Http\Controllers\Admin\ShiftPatternController::class, 'index'])->name('shift-patterns.index');
            Route::post('shift-patterns', [\App\Http\Controllers\Admin\ShiftPatternController::class, 'store'])->name('shift-patterns.store');
            Route::put('shift-patterns/{shiftPattern}', [\App\Http\Controllers\Admin\ShiftPatternController::class, 'update'])->name('shift-patterns.update');
            Route::delete('shift-patterns/{shiftPattern}', [\App\Http\Controllers\Admin\ShiftPatternController::class, 'destroy'])->name('shift-patterns.destroy');

            Route::get('hr-requests', [\App\Http\Controllers\Admin\HrRequestController::class, 'index'])->name('hr-requests.index');
            Route::post('hr-requests/bulk-approve', [\App\Http\Controllers\Admin\HrRequestController::class, 'bulkApprove'])->name('hr-requests.bulk-approve');
            Route::post('hr-requests/{type}/{id}/approve', [\App\Http\Controllers\Admin\HrRequestController::class, 'approve'])->whereNumber('id')->name('hr-requests.approve');
            Route::post('hr-requests/{type}/{id}/reject', [\App\Http\Controllers\Admin\HrRequestController::class, 'reject'])->whereNumber('id')->name('hr-requests.reject');
            Route::post('hr-requests/{type}/{id}/cancel', [\App\Http\Controllers\Admin\HrRequestController::class, 'cancel'])->whereNumber('id')->name('hr-requests.cancel');
            Route::get('hr-requests/{type}/{id}/attachment', [\App\Http\Controllers\Admin\HrRequestController::class, 'attachment'])->whereNumber('id')->name('hr-requests.attachment');

            Route::get('attendance-corrections', [\App\Http\Controllers\Admin\AttendanceCorrectionController::class, 'index'])->name('attendance-corrections.index');
            Route::post('attendance-corrections', [\App\Http\Controllers\Admin\AttendanceCorrectionController::class, 'store'])->name('attendance-corrections.store');
            Route::get('overtimes', [\App\Http\Controllers\Admin\OvertimeController::class, 'index'])->name('overtimes.index');
            Route::post('overtimes', [\App\Http\Controllers\Admin\OvertimeController::class, 'store'])->name('overtimes.store');

            Route::get('leave-types', [\App\Http\Controllers\Admin\LeaveTypeController::class, 'index'])->name('leave-types.index');
            Route::post('leave-types', [\App\Http\Controllers\Admin\LeaveTypeController::class, 'store'])->name('leave-types.store');
            Route::put('leave-types/{leaveType}', [\App\Http\Controllers\Admin\LeaveTypeController::class, 'update'])->name('leave-types.update');
            Route::delete('leave-types/{leaveType}', [\App\Http\Controllers\Admin\LeaveTypeController::class, 'destroy'])->name('leave-types.destroy');
            Route::get('leave-balances', [\App\Http\Controllers\Admin\LeaveBalanceController::class, 'index'])->name('leave-balances.index');
            Route::post('leave-balances/adjust', [\App\Http\Controllers\Admin\LeaveBalanceController::class, 'adjust'])->name('leave-balances.adjust');
            Route::delete('leave-balances/adjustments/{adjustment}', [\App\Http\Controllers\Admin\LeaveBalanceController::class, 'destroyAdjustment'])->name('leave-balances.adjustments.destroy');

            Route::middleware('can:hr-requests.self-service')->group(function () {
                Route::get('self-service', [\App\Http\Controllers\Admin\SelfServiceController::class, 'index'])->name('self-service.index');
                Route::post('self-service/{kind}', [\App\Http\Controllers\Admin\SelfServiceController::class, 'store'])->whereIn('kind', \App\Http\Controllers\Admin\SelfServiceController::KINDS)->name('self-service.store');
                Route::get('self-service/payslips/{payslip}/pdf', [\App\Http\Controllers\Admin\SelfServiceController::class, 'payslip'])->name('self-service.payslip');
            });
        });

        // Reimbursement & Kasbon: modul berbayar (butuh Absensi).
        Route::middleware('module:hr_claims')->group(function () {
            Route::get('reimbursements', [\App\Http\Controllers\Admin\ReimbursementController::class, 'index'])->name('reimbursements.index');
            Route::post('reimbursements', [\App\Http\Controllers\Admin\ReimbursementController::class, 'store'])->name('reimbursements.store');
            Route::post('reimbursements/{reimbursement}/pay', [\App\Http\Controllers\Admin\ReimbursementController::class, 'pay'])->name('reimbursements.pay');
            Route::post('reimbursement-types', [\App\Http\Controllers\Admin\ReimbursementController::class, 'storeType'])->name('reimbursement-types.store');
            Route::put('reimbursement-types/{type}', [\App\Http\Controllers\Admin\ReimbursementController::class, 'updateType'])->name('reimbursement-types.update');
            Route::delete('reimbursement-types/{type}', [\App\Http\Controllers\Admin\ReimbursementController::class, 'destroyType'])->name('reimbursement-types.destroy');
            Route::get('employee-loans', [\App\Http\Controllers\Admin\EmployeeLoanController::class, 'index'])->name('employee-loans.index');
            Route::post('employee-loans', [\App\Http\Controllers\Admin\EmployeeLoanController::class, 'store'])->name('employee-loans.store');
            Route::get('employee-loans/{employeeLoan}', [\App\Http\Controllers\Admin\EmployeeLoanController::class, 'show'])->name('employee-loans.show');
            Route::post('employee-loans/{employeeLoan}/installments/{installment}/pay', [\App\Http\Controllers\Admin\EmployeeLoanController::class, 'payInstallment'])->name('employee-loans.installments.pay');
        });

        // Penggajian: modul turunan Absensi (ModuleAccess 'payroll' butuh 'attendance').
        Route::middleware('module:payroll')->group(function () {
            Route::get('payroll', [PayrollRunController::class, 'index'])->name('payroll.index');
            Route::post('payroll', [PayrollRunController::class, 'store'])->name('payroll.store');
            Route::get('payroll/{payroll}', [PayrollRunController::class, 'show'])->whereNumber('payroll')->name('payroll.show');
            Route::put('payroll/{payroll}', [PayrollRunController::class, 'update'])->whereNumber('payroll')->name('payroll.update');
            Route::delete('payroll/{payroll}', [PayrollRunController::class, 'destroy'])->whereNumber('payroll')->name('payroll.destroy');
            Route::post('payroll/{payroll}/recalculate', [PayrollRunController::class, 'recalculate'])->name('payroll.recalculate');
            Route::post('payroll/{payroll}/approve', [PayrollRunController::class, 'approve'])->name('payroll.approve');
            Route::post('payroll/{payroll}/reopen', [PayrollRunController::class, 'reopen'])->name('payroll.reopen');
            Route::post('payroll/{payroll}/pay', [PayrollRunController::class, 'pay'])->name('payroll.pay');
            Route::put('payroll/{payroll}/payslips/{payslip}', [PayrollRunController::class, 'updatePayslip'])->name('payroll.payslips.update');
            Route::get('payroll/{payroll}/export', [PayrollRunController::class, 'export'])->name('payroll.export');
            Route::get('payroll/{payroll}/bank/export', [PayrollRunController::class, 'bank'])->name('payroll.bank');
            Route::get('payroll/{payroll}/bpjs/export', [PayrollRunController::class, 'bpjs'])->name('payroll.bpjs');
            Route::get('payroll/{payroll}/tax/export', [PayrollRunController::class, 'tax'])->name('payroll.tax');
            Route::get('payroll/{payroll}/slips/pdf', [PayrollRunController::class, 'slips'])->name('payroll.slips');
            Route::get('payroll/{payroll}/payslips/{payslip}/pdf', [PayrollRunController::class, 'slip'])->name('payroll.payslips.pdf');

            Route::get('payroll-employees', [PayrollEmployeeController::class, 'index'])->name('payroll-employees.index');
            Route::get('payroll-employees/{employee}/edit', [PayrollEmployeeController::class, 'edit'])->name('payroll-employees.edit');
            Route::put('payroll-employees/{employee}', [PayrollEmployeeController::class, 'update'])->name('payroll-employees.update');

            Route::get('payroll-components', [PayrollComponentController::class, 'index'])->name('payroll-components.index');
            Route::post('payroll-components', [PayrollComponentController::class, 'store'])->name('payroll-components.store');
            Route::put('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'update'])->name('payroll-components.update');
            Route::delete('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'destroy'])->name('payroll-components.destroy');

            Route::get('payroll-tax', [PayrollTaxTableController::class, 'index'])->name('payroll-tax.index');
            Route::post('payroll-tax/reset', [PayrollTaxTableController::class, 'reset'])->name('payroll-tax.reset');
            Route::put('payroll-tax/{table}', [PayrollTaxTableController::class, 'update'])->whereIn('table', array_keys(TaxDefaults::TABLES))->name('payroll-tax.update');
        });

        Route::put('users/{user}/permissions', [UserController::class, 'updatePermissions'])->name('users.permissions.update');
        // Bahan Baku, Pembelian, Produksi, Akuntansi (modul opsional).
        require __DIR__.'/manufacturing.php';

        Route::resource('users', UserController::class);
        Route::resource('roles', RoleController::class)->except('show');

        // Pengaturan Modul: izinnya diperiksa per modul di controller.
        Route::get('settings', [ModuleSettingController::class, 'index'])->name('settings.index');
        Route::put('settings/{module}', [ModuleSettingController::class, 'update'])
            ->where('module', '[a-z0-9_-]+')->name('settings.update');
    });

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

// Tampilan admin Next.js (hasil build statis, lihat frontend/README.md).
Route::middleware('auth')
    ->get('app/{path?}', AppShellController::class)
    ->where('path', '.*')
    ->name('app');

require __DIR__.'/auth.php';
