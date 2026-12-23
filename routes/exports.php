<?php

use App\Exports\ThrottleExports;
use App\Http\Controllers\ExportController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('exportacoes')->name('exports.')->group(function (): void {
    Route::get('/', [ExportController::class, 'index'])->name('index');
    Route::post('/', [ExportController::class, 'store'])->middleware(ThrottleExports::class.':5,60,export:')->name('store');
    Route::get('/{id}/ficheiro', [ExportController::class, 'download'])->whereUuid('id')->name('download');
    Route::get('/{id}/dicionario', [ExportController::class, 'manifest'])->whereUuid('id')->name('manifest');
});
