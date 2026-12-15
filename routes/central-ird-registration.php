<?php

use App\Http\Controllers\Central\IrdRegistrationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:platform')->prefix('ird-registration')->name('central.ird-registration.')->group(function () {
    Route::get('/', [IrdRegistrationController::class, 'index'])->name('index');
    Route::get('/zip', [IrdRegistrationController::class, 'zip'])->name('zip');
    Route::get('/{document}/pdf', [IrdRegistrationController::class, 'pdf'])->name('pdf');
});
