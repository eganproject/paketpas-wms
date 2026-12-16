<?php

/*
 * Rute modul opsional Bahan Baku, Pembelian, Produksi, dan Akuntansi.
 * Di-require dari dalam grup admin di routes/web.php (awalan /admin,
 * nama admin.). Tiap grup ditutup middleware module:<kode> bila modulnya
 * tidak termasuk paket klien.
 */

use App\Http\Controllers\Admin\Accounting\AccountController;
use App\Http\Controllers\Admin\Accounting\FinancialReportController;
use App\Http\Controllers\Admin\Accounting\JournalController;
use App\Http\Controllers\Admin\Manufacturing\BomController;
use App\Http\Controllers\Admin\Manufacturing\InventoryValuationController;
use App\Http\Controllers\Admin\Manufacturing\MaterialAdjustmentController;
use App\Http\Controllers\Admin\Manufacturing\MaterialController;
use App\Http\Controllers\Admin\Manufacturing\ProductionOrderController;
use App\Http\Controllers\Admin\Purchasing\PurchaseBillController;
use App\Http\Controllers\Admin\Purchasing\PurchaseOrderController;
use Illuminate\Support\Facades\Route;

Route::middleware('module:materials')->group(function () {
    Route::resource('materials', MaterialController::class);
    Route::resource('material-adjustments', MaterialAdjustmentController::class)->only(['index', 'create', 'store', 'show'])
        ->parameters(['material-adjustments' => 'materialAdjustment']);
});

Route::middleware('module:purchasing')->group(function () {
    Route::get('purchase-orders/{purchaseOrder}/pdf', [PurchaseOrderController::class, 'pdf'])->name('purchase-orders.pdf');
    Route::post('purchase-orders/{purchaseOrder}/place', [PurchaseOrderController::class, 'place'])->name('purchase-orders.place');
    Route::post('purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');
    Route::post('purchase-orders/{purchaseOrder}/close', [PurchaseOrderController::class, 'close'])->name('purchase-orders.close');
    Route::get('purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receiveForm'])->name('purchase-orders.receive');
    Route::post('purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive'])->name('purchase-orders.receive.store');
    Route::get('purchase-orders/{purchaseOrder}/bill', [PurchaseOrderController::class, 'billForm'])->name('purchase-orders.bill');
    Route::post('purchase-orders/{purchaseOrder}/bill', [PurchaseOrderController::class, 'bill'])->name('purchase-orders.bill.store');
    Route::resource('purchase-orders', PurchaseOrderController::class)->parameters(['purchase-orders' => 'purchaseOrder']);

    Route::get('purchase-bills', [PurchaseBillController::class, 'index'])->name('purchase-bills.index');
    Route::get('purchase-bills/{purchaseBill}', [PurchaseBillController::class, 'show'])->name('purchase-bills.show');
    Route::post('purchase-bills/{purchaseBill}/pay', [PurchaseBillController::class, 'pay'])->name('purchase-bills.pay');
    Route::post('purchase-bills/{purchaseBill}/cancel', [PurchaseBillController::class, 'cancel'])->name('purchase-bills.cancel');
    Route::post('purchase-bills/{purchaseBill}/payments/{payment}/void', [PurchaseBillController::class, 'voidPayment'])->name('purchase-bills.payments.void');
});

Route::middleware('module:production')->group(function () {
    Route::resource('boms', BomController::class);

    Route::post('production-orders/{productionOrder}/start', [ProductionOrderController::class, 'start'])->name('production-orders.start');
    Route::post('production-orders/{productionOrder}/issue', [ProductionOrderController::class, 'issue'])->name('production-orders.issue');
    Route::get('production-orders/{productionOrder}/complete', [ProductionOrderController::class, 'completeForm'])->name('production-orders.complete');
    Route::post('production-orders/{productionOrder}/complete', [ProductionOrderController::class, 'complete'])->name('production-orders.complete.store');
    Route::post('production-orders/{productionOrder}/cancel', [ProductionOrderController::class, 'cancel'])->name('production-orders.cancel');
    Route::resource('production-orders', ProductionOrderController::class)->parameters(['production-orders' => 'productionOrder']);
});

// Nilai persediaan & HPP: laporan inti (barang jadi selalu punya HPP);
// bagian bahan baku dan WIP hanya muncul bila modulnya menyala.
Route::get('reports/inventory-valuation', [InventoryValuationController::class, 'index'])->name('reports.inventory-valuation');

Route::middleware('module:accounting')->group(function () {
    Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::put('accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
    Route::get('accounts/{account}', [AccountController::class, 'show'])->name('accounts.show');

    Route::get('journals', [JournalController::class, 'index'])->name('journals.index');
    Route::get('journals/create', [JournalController::class, 'create'])->name('journals.create');
    Route::post('journals', [JournalController::class, 'store'])->name('journals.store');
    Route::get('journals/{journal}', [JournalController::class, 'show'])->name('journals.show');
    Route::post('journals/{journal}/void', [JournalController::class, 'void'])->name('journals.void');
    Route::post('journals/rebuild', [JournalController::class, 'rebuild'])->name('journals.rebuild');

    Route::get('financial-reports/trial-balance', [FinancialReportController::class, 'trialBalance'])->name('financial-reports.trial-balance');
    Route::get('financial-reports/profit-loss', [FinancialReportController::class, 'profitLoss'])->name('financial-reports.profit-loss');
    Route::get('financial-reports/balance-sheet', [FinancialReportController::class, 'balanceSheet'])->name('financial-reports.balance-sheet');
});
