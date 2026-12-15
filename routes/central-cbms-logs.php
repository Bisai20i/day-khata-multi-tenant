<?php

declare(strict_types=1);

use App\Http\Controllers\Central\Tenants\CbmsLogController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Central: Tenant CBMS Logs
|--------------------------------------------------------------------------
|
| Lets a platform admin review one tenant's CBMS (IRD e-billing) sync log
| and resolve a stuck row: retry the send, or mark it sent after checking
| the IRD portal. All routes here must be protected by the "platform" guard
| (auth:platform). {log} is a plain integer id, not a bound model: the rows
| live in the tenant's own database, which route-model binding on the
| central request cannot reach (see CbmsLogController).
|
*/

Route::middleware('auth:platform')->prefix('tenants/{tenant}/cbms-logs')->name('central.tenants.cbms-logs.')->group(function () {
    Route::get('/', [CbmsLogController::class, 'index'])->name('index');
    Route::get('/{log}', [CbmsLogController::class, 'show'])->where('log', '[0-9]{1,18}')->name('show');
    Route::post('/{log}/retry', [CbmsLogController::class, 'retry'])->where('log', '[0-9]{1,18}')->middleware('can:platform-owner')->name('retry');
    Route::post('/{log}/mark-sent', [CbmsLogController::class, 'markSent'])->where('log', '[0-9]{1,18}')->middleware('can:platform-owner')->name('mark-sent');
});
