<?php

use App\Http\Controllers\Tenant\HelpController;
use Illuminate\Support\Facades\Route;

Route::name('tenant.help.')->prefix('help')->middleware('can:help.view')->group(function () {
    Route::get('/', [HelpController::class, 'index'])->name('index');
    Route::get('/manual', [HelpController::class, 'manual'])->name('manual');
});
