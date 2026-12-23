<?php

use App\Http\Controllers\ApiController;
use App\Read\ApiKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['throttle:120,1', ApiKey::class])->group(function (): void {
    Route::get('eventos', [ApiController::class, 'search']);
    Route::get('eventos/{referencia}', [ApiController::class, 'event'])->where('referencia', '(LO|NP)[0-9]+');
    Route::get('eventos/{referencia}/lances', [ApiController::class, 'lances'])->where('referencia', '(LO|NP)[0-9]+');
    Route::get('eventos/{referencia}/versoes', [ApiController::class, 'versions'])->where('referencia', '(LO|NP)[0-9]+');
    Route::get('imoveis/{id}', [ApiController::class, 'property'])->where('id', '[1-9][0-9]{0,18}');
    Route::get('estatisticas', [ApiController::class, 'statistics']);

    require __DIR__.'/api-exports.php';
});
