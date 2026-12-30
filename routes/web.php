<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::view('/entrar', 'auth.login')->name('login');
    Route::post('/entrar', [SessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/sair', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/', [ArchiveController::class, 'dashboard'])->name('dashboard');
    Route::post('/zonas', [App\Http\Controllers\ZoneController::class, 'store'])->name('zones.store');
    Route::put('/zonas/{id}', [App\Http\Controllers\ZoneController::class, 'store'])->whereNumber('id')->name('zones.update');
    Route::delete('/zonas/{id}', [App\Http\Controllers\ZoneController::class, 'destroy'])->whereNumber('id')->name('zones.destroy');
    Route::get('/pesquisa', [ArchiveController::class, 'index'])->name('events.index');
    Route::get('/eventos/{referencia}', [ArchiveController::class, 'event'])->where('referencia', '(LO|NP)[0-9]+')->name('events.show');
    Route::get('/imoveis/{id}', [ArchiveController::class, 'property'])->whereNumber('id')->name('properties.show');
    Route::get('/fotografias/{id}', [ArchiveController::class, 'photo'])->whereNumber('id')->name('photos.show');
    Route::get('/analise', [ArchiveController::class, 'analytics'])->name('analytics');

    Route::middleware('can:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/', [AdminController::class, 'index'])->name('index');
        Route::post('/varrer', [AdminController::class, 'sweep'])->name('sweep');
        Route::post('/tarefas/{id}/repetir', [AdminController::class, 'retry'])->whereNumber('id')->name('retry');
        Route::post('/alertas/resolver-selecionados', [AdminController::class, 'resolveSelected'])->name('resolve-selected');
        Route::post('/alertas/{id}/resolver', [AdminController::class, 'resolve'])->whereNumber('id')->name('resolve');
        Route::post('/ligacoes/{id}', [AdminController::class, 'review'])->whereNumber('id')->name('review');
        Route::post('/eventos/{id}/ligacao', [AdminController::class, 'link'])->whereNumber('id')->name('link');
        Route::post('/fotografias/{id}', [AdminController::class, 'photo'])->whereNumber('id')->name('photo');
    });
});

if (is_file(__DIR__.'/exports.php')) {
    require __DIR__.'/exports.php';
}
