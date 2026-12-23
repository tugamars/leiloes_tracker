<?php

use App\Exports\ThrottleExports;
use App\Http\Controllers\ExportController;
use Illuminate\Support\Facades\Route;

Route::prefix('exportacoes')->name('api.exports.')->group(function (): void {
    Route::post('/', [ExportController::class, 'store'])->middleware(ThrottleExports::class.':5,60,export:')->name('store');
    Route::get('/{id}', [ExportController::class, 'show'])->whereUuid('id')->name('show');
    Route::get('/{id}/ficheiro', [ExportController::class, 'download'])->whereUuid('id')->name('download');
    Route::get('/{id}/dicionario', [ExportController::class, 'manifest'])->whereUuid('id')->name('manifest');
});
