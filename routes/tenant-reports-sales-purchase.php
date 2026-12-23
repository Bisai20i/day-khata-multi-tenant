<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Reports\AbbreviatedSalesSummaryController;
use App\Http\Controllers\Tenant\Reports\BillItemLedgerController;
use App\Http\Controllers\Tenant\Reports\RegisterDownloadController;
use App\Http\Controllers\Tenant\Reports\SalesPurchaseRegisterExportController;
use App\Http\Controllers\Tenant\Reports\SalesPurchaseReportController;
use App\Http\Controllers\Tenant\Reports\Schedule5Controller;
use App\Http\Controllers\Tenant\Reports\TaxBookDownloadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Tenant: Sales/Purchase Reports
|--------------------------------------------------------------------------
|
| Required from routes/tenant.php inside its auth:web group. Split into
| its own file per the parallel-work convention (see mem.md gotcha #5) -
| owned entirely by the Sales/Purchase Reports build pass, do not add
| accounting/inventory report routes here.
|
*/

Route::name('tenant.reports.')->prefix('reports')->group(function () {
    Route::get('/sales-register', [SalesPurchaseReportController::class, 'salesRegister'])->middleware('can:sales_reports.view')->name('sales-register');
    Route::get('/purchase-register', [SalesPurchaseReportController::class, 'purchaseRegister'])->middleware('can:purchase_reports.view')->name('purchase-register');
    Route::get('/sales-register/export', [SalesPurchaseRegisterExportController::class, 'salesRegisterExport'])->middleware(['can:sales_reports.view', 'can:sales_reports.export'])->name('sales-register.export');
    Route::get('/purchase-register/export', [SalesPurchaseRegisterExportController::class, 'purchaseRegisterExport'])->middleware(['can:purchase_reports.view', 'can:purchase_reports.export'])->name('purchase-register.export');
    Route::get('/sales-vat-book', [SalesPurchaseReportController::class, 'salesVatBook'])->middleware('can:tax_reports.view')->name('sales-vat-book');
    Route::get('/sales-vat-book/export', [SalesPurchaseReportController::class, 'salesVatBookExport'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('sales-vat-book.export');
    Route::get('/abbreviated-sales-summary', [AbbreviatedSalesSummaryController::class, 'index'])->middleware('can:tax_reports.view')->name('abbreviated-sales-summary');
    Route::get('/abbreviated-sales-summary/export', [AbbreviatedSalesSummaryController::class, 'export'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('abbreviated-sales-summary.export');
    Route::get('/abbreviated-sales-summary/pdf', [AbbreviatedSalesSummaryController::class, 'pdf'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('abbreviated-sales-summary.pdf');
    Route::get('/schedule-5', [Schedule5Controller::class, 'index'])->middleware('can:tax_reports.view')->name('schedule-5');
    Route::get('/schedule-5/export', [Schedule5Controller::class, 'export'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('schedule-5.export');
    Route::get('/schedule-5/pdf', [Schedule5Controller::class, 'pdf'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('schedule-5.pdf');
    Route::get('/schedule-5/xml', [Schedule5Controller::class, 'xml'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('schedule-5.xml');
    Route::get('/purchase-vat-book', [SalesPurchaseReportController::class, 'purchaseVatBook'])->middleware('can:tax_reports.view')->name('purchase-vat-book');
    Route::get('/purchase-vat-book/export', [SalesPurchaseReportController::class, 'purchaseVatBookExport'])->middleware(['can:tax_reports.view', 'can:tax_reports.export'])->name('purchase-vat-book.export');
    Route::get('/sales-return-register', [SalesPurchaseReportController::class, 'salesReturnRegister'])->middleware('can:sales_reports.view')->name('sales-return-register');
    Route::get('/sales-return-register/export', [SalesPurchaseReportController::class, 'salesReturnRegisterExport'])->middleware(['can:sales_reports.view', 'can:sales_reports.export'])->name('sales-return-register.export');
    Route::get('/purchase-return-register', [SalesPurchaseReportController::class, 'purchaseReturnRegister'])->middleware('can:purchase_reports.view')->name('purchase-return-register');
    Route::get('/purchase-return-register/export', [SalesPurchaseReportController::class, 'purchaseReturnRegisterExport'])->middleware(['can:purchase_reports.view', 'can:purchase_reports.export'])->name('purchase-return-register.export');
    Route::get('/aged-receivables', [SalesPurchaseReportController::class, 'agedReceivables'])->middleware('can:receivables_reports.view')->name('aged-receivables');
    Route::get('/aged-receivables/pdf', [SalesPurchaseReportController::class, 'agedReceivablesPdf'])->middleware(['can:receivables_reports.view', 'can:receivables_reports.export'])->name('aged-receivables.pdf');
    Route::get('/aged-receivables/export', [SalesPurchaseReportController::class, 'agedReceivablesExport'])->middleware(['can:receivables_reports.view', 'can:receivables_reports.export'])->name('aged-receivables.export');
    Route::get('/aged-payables', [SalesPurchaseReportController::class, 'agedPayables'])->middleware('can:payables_reports.view')->name('aged-payables');
    Route::get('/aged-payables/pdf', [SalesPurchaseReportController::class, 'agedPayablesPdf'])->middleware(['can:payables_reports.view', 'can:payables_reports.export'])->name('aged-payables.pdf');
    Route::get('/aged-payables/export', [SalesPurchaseReportController::class, 'agedPayablesExport'])->middleware(['can:payables_reports.view', 'can:payables_reports.export'])->name('aged-payables.export');
    Route::get('/debtors', [SalesPurchaseReportController::class, 'debtors'])->middleware('can:receivables_reports.view')->name('debtors');
    Route::get('/debtors/export', [SalesPurchaseReportController::class, 'debtorsExport'])->middleware(['can:receivables_reports.view', 'can:receivables_reports.export'])->name('debtors.export');
    Route::get('/debtors/pdf', [SalesPurchaseReportController::class, 'debtorsPdf'])->middleware(['can:receivables_reports.view', 'can:receivables_reports.export'])->name('debtors.pdf');
    Route::get('/creditors', [SalesPurchaseReportController::class, 'creditors'])->middleware('can:payables_reports.view')->name('creditors');
    Route::get('/creditors/export', [SalesPurchaseReportController::class, 'creditorsExport'])->middleware(['can:payables_reports.view', 'can:payables_reports.export'])->name('creditors.export');
    Route::get('/creditors/pdf', [SalesPurchaseReportController::class, 'creditorsPdf'])->middleware(['can:payables_reports.view', 'can:payables_reports.export'])->name('creditors.pdf');

    // PDF and XML downloads of the VAT books and return registers (ird.md #10).
    // Each carries the same gates as its Excel export route above.
    foreach ([
        'sales-vat-book' => 'tax_reports',
        'purchase-vat-book' => 'tax_reports',
        'sales-return-register' => 'sales_reports',
        'purchase-return-register' => 'purchase_reports',
    ] as $book => $permissionGroup) {
        foreach (['pdf', 'xml'] as $format) {
            Route::get("/{$book}/{$format}", [TaxBookDownloadController::class, $format])
                ->defaults('book', $book)
                ->middleware(["can:{$permissionGroup}.view", "can:{$permissionGroup}.export"])
                ->name("{$book}.{$format}");
        }
    }
    // Sales and Purchase Ledger: every posted bill with its item lines.
    foreach ([
        'sales-ledger' => 'sales_reports',
        'purchase-ledger' => 'purchase_reports',
    ] as $ledger => $permissionGroup) {
        Route::get("/{$ledger}", [BillItemLedgerController::class, 'index'])
            ->defaults('ledger', $ledger)
            ->middleware("can:{$permissionGroup}.view")
            ->name($ledger);

        foreach (['export', 'csv', 'pdf'] as $download) {
            Route::get("/{$ledger}/{$download}", [BillItemLedgerController::class, $download])
                ->defaults('ledger', $ledger)
                ->middleware(["can:{$permissionGroup}.view", "can:{$permissionGroup}.export"])
                ->name("{$ledger}.{$download}");
        }
    }

    // PDF and XML downloads of the sales and purchase registers (ird.md #10).
    foreach ([
        'sales-register' => 'sales_reports',
        'purchase-register' => 'purchase_reports',
    ] as $register => $permissionGroup) {
        foreach (['pdf', 'xml'] as $format) {
            Route::get("/{$register}/{$format}", [RegisterDownloadController::class, $format])
                ->defaults('register', $register)
                ->middleware(["can:{$permissionGroup}.view", "can:{$permissionGroup}.export"])
                ->name("{$register}.{$format}");
        }
    }
});
