<?php

use App\Http\Controllers\AcademicController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\ProfileController;
use App\Http\Middleware\AcademicAccess;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'));

Route::middleware(['auth', AcademicAccess::class.':admin,teacher'])->group(function () {
    Route::get('/inicio', [AcademicController::class, 'dashboard'])->name('dashboard');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/direccion', [AcademicController::class, 'groups'])->name('direction.index');
    Route::get('/direccion/{group}/{period?}', [AcademicController::class, 'direction'])->name('direction.show');
    Route::put('/direccion/{group}/{period}', [AcademicController::class, 'saveDirection'])->name('direction.update');
    Route::get('/boletines/{group}/{period}/{enrollment?}', [AcademicController::class, 'download'])->name('reports.download');
});

Route::middleware(['auth', AcademicAccess::class.':teacher'])->group(function () {
    Route::get('/planillas', [AcademicController::class, 'sheets'])->name('sheets.index');
    Route::get('/planillas/{assignment}/{period?}', [AcademicController::class, 'sheet'])->name('sheets.show');
    Route::put('/planillas/{assignment}/{period}', [AcademicController::class, 'saveSheet'])->name('sheets.update');
});

Route::middleware(['auth', AcademicAccess::class.':admin'])->prefix('gestion')->group(function () {
    Route::post('/periodos/pesos/{year}', [CatalogController::class, 'saveWeights'])->name('catalog.weights');
    Route::get('/{section}/{id?}', [CatalogController::class, 'index'])->whereNumber('id')->name('catalog.index');
    Route::post('/{section}/{id?}', [CatalogController::class, 'save'])->whereNumber('id')->name('catalog.save');
    Route::delete('/{section}/{id}', [CatalogController::class, 'destroy'])->whereNumber('id')->name('catalog.destroy');
});

require __DIR__.'/auth.php';
