<?php

use App\Http\Controllers\AcademicController;
use App\Http\Controllers\AnnualController;
use App\Http\Controllers\AuditController;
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
    Route::get('/auditoria', [AuditController::class, 'index'])->name('audit.index');
    Route::get('/auditoria/exportar', [AuditController::class, 'export'])->name('audit.export');
    Route::get('/auditoria/calificaciones/{scoreId}', [AuditController::class, 'score'])->whereNumber('scoreId')->name('audit.score');
    Route::get('/auditoria/calificaciones/{scoreId}/exportar', [AuditController::class, 'export'])->whereNumber('scoreId')->name('audit.score.export');
    Route::get('/academico', [AnnualController::class, 'index'])->name('annual.index');
    Route::get('/academico/{year}/{section}', [AnnualController::class, 'show'])->whereNumber('year')
        ->whereIn('section', ['results', 'recoveries', 'promotion', 'close', 'policy'])->name('annual.show');
    Route::get('/historial/{student}', [AnnualController::class, 'history'])->name('annual.history');
    Route::post('/academico/{year}/criterios', [AnnualController::class, 'policy'])->name('annual.policy');
    Route::post('/academico/{year}/cerrar', [AnnualController::class, 'close'])->name('annual.close');
    Route::post('/academico/{year}/reabrir', [AnnualController::class, 'reopen'])->name('annual.reopen');
    Route::post('/academico/matricula/{enrollment}/decision', [AnnualController::class, 'decide'])->name('annual.decide');
    Route::post('/academico/matricula/{enrollment}/recuperacion', [AnnualController::class, 'recover'])->name('annual.recover');
    Route::post('/academico/{year}/promocion/{destination}/vista-previa', [AnnualController::class, 'promotionPreview'])->name('annual.promotion.preview');
    Route::post('/academico/{year}/promocion/{destination}', [AnnualController::class, 'transfer'])->name('annual.promotion.transfer');
    Route::post('/periodos/pesos/{year}', [CatalogController::class, 'saveWeights'])->name('catalog.weights');
    Route::get('/{section}/{id?}', [CatalogController::class, 'index'])->whereNumber('id')->name('catalog.index');
    Route::post('/{section}/{id?}', [CatalogController::class, 'save'])->whereNumber('id')->name('catalog.save');
    Route::delete('/{section}/{id}', [CatalogController::class, 'destroy'])->whereNumber('id')->name('catalog.destroy');
});

require __DIR__.'/auth.php';
