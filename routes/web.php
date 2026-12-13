<?php

use App\Http\Controllers\AcademicController;
use App\Http\Controllers\AnnualController;
use App\Http\Controllers\AttendanceAdministrationController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\FamilyAdministrationController;
use App\Http\Controllers\FamilyPortalController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\TimetableController;
use App\Http\Middleware\AcademicAccess;
use App\Http\Middleware\FamilyAccess;
use Illuminate\Support\Facades\Route;

Route::view('/', 'ie.home')->name('home');
Route::get('/escudo-institucional', [BackupController::class, 'logo'])->name('school.logo');

Route::middleware(['auth', AcademicAccess::class.':admin'])->prefix('sistema/copias')->name('backups.')
    ->controller(BackupController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'create')->name('create');
        Route::put('/configuracion', 'settings')->name('settings');
        Route::post('/{id}/verificar', 'verify')->whereUuid('id')->name('verify');
        Route::post('/{id}/descargar', 'download')->whereUuid('id')->name('download');
        Route::post('/{id}/preparar', 'prepare')->whereUuid('id')->name('prepare');
        Route::post('/{id}/restaurar', 'restore')->whereUuid('id')->name('restore');
        Route::delete('/{id}', 'delete')->whereUuid('id')->name('delete');
    });

Route::middleware(['auth', AcademicAccess::class.':guardian,student', FamilyAccess::class])->prefix('portal')->name('family.')->group(function () {
    Route::get('/', [FamilyPortalController::class, 'index'])->name('index');
    Route::get('/perfil', [FamilyPortalController::class, 'profile'])->name('profile');
    Route::put('/perfil/contrasena', [FamilyPortalController::class, 'password'])->middleware('throttle:6,1')->name('password');
    Route::get('/estudiantes/{student}/{tab?}', [FamilyPortalController::class, 'show'])->whereNumber('student')
        ->whereIn('tab', ['overview', 'grades', 'attendance', 'schedule', 'reports', 'announcements', 'notifications'])->name('show');
    Route::get('/estudiantes/{student}/boletines/{publication}', [FamilyPortalController::class, 'download'])
        ->whereNumber(['student', 'publication'])->name('download');
    Route::post('/estudiantes/{student}/notificaciones', [FamilyPortalController::class, 'read'])->whereNumber('student')->name('read');
    Route::post('/estudiantes/{student}/justificaciones', [FamilyPortalController::class, 'justify'])->whereNumber('student')->middleware('throttle:15,1')->name('justify');
});

Route::middleware(['auth', AcademicAccess::class.':admin'])->prefix('gestion/portal')->name('family.admin.')->group(function () {
    Route::get('/', [FamilyAdministrationController::class, 'index'])->name('index');
    Route::post('/acudientes', [FamilyAdministrationController::class, 'createGuardian'])->name('create');
    Route::get('/acudientes/{guardian}', [FamilyAdministrationController::class, 'guardian'])->name('guardian');
    Route::post('/acudientes/{guardian}/cuenta', [FamilyAdministrationController::class, 'provisionGuardian'])->name('guardian.account');
    Route::post('/acudientes/{guardian}/autorizaciones', [FamilyAdministrationController::class, 'link'])->name('link');
    Route::post('/acudientes/{guardian}/autorizaciones/{authorization}/revocar', [FamilyAdministrationController::class, 'revoke'])->whereNumber('authorization')->name('revoke');
    Route::get('/estudiantes/{student}', [FamilyAdministrationController::class, 'student'])->name('student');
    Route::post('/estudiantes/{student}/cuenta', [FamilyAdministrationController::class, 'provisionStudent'])->name('student.account');
    Route::post('/cuentas/{account}', [FamilyAdministrationController::class, 'account'])->name('account');
    Route::post('/matriculas/{enrollment}/periodos/{period}/publicar', [FamilyAdministrationController::class, 'publish'])->name('publish');
    Route::post('/publicaciones/{publication}/retirar', [FamilyAdministrationController::class, 'withdraw'])->whereNumber('publication')->name('withdraw');
    Route::post('/comunicados', [FamilyAdministrationController::class, 'announce'])->name('announce');
});

Route::middleware(['auth', AcademicAccess::class.':admin,teacher'])->group(function () {
    Route::prefix('horarios')->name('timetable.')->group(function () {
        Route::get('/', [TimetableController::class, 'index'])->name('index');
        Route::get('/{year}/version/{version}', [TimetableController::class, 'show'])->whereNumber('version')->name('show');
        Route::get('/{year}/version/{version}/pdf', [TimetableController::class, 'pdf'])->whereNumber('version')->name('pdf');
        Route::middleware(AcademicAccess::class.':admin')->group(function () {
            Route::get('/{year}/configuracion', [TimetableController::class, 'configuration'])->name('configuration');
            Route::post('/{year}/configuracion/{kind}', [TimetableController::class, 'configure'])->name('configure');
            Route::delete('/{year}/disponibilidad/{window}', [TimetableController::class, 'removeAvailability'])->name('availability.delete');
            Route::post('/{year}/version', [TimetableController::class, 'create'])->name('create');
            Route::post('/{year}/version/{version}/clase', [TimetableController::class, 'entry'])->name('entry');
            Route::delete('/{year}/version/{version}/clase/{entry}', [TimetableController::class, 'remove'])->name('remove');
            Route::post('/{year}/version/{version}/propuesta', [TimetableController::class, 'generate'])->name('generate');
            Route::post('/{year}/version/{version}/publicar', [TimetableController::class, 'publish'])->name('publish');
            Route::post('/{year}/version/{version}/archivar', [TimetableController::class, 'archive'])->name('archive');
            Route::post('/{year}/version/{version}/clase/{entry}/excepcion', [TimetableController::class, 'exception'])->name('exception');
        });
    });

    Route::prefix('asistencia')->name('attendance.')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::get('/grupos/{group}', [AttendanceController::class, 'group'])->name('group');
        Route::post('/grupos/{group}/planillas', [AttendanceController::class, 'start'])->name('start');
        Route::get('/grupos/{group}/planillas/{session}', [AttendanceController::class, 'sheet'])->whereNumber('session')->name('sheet');
        Route::put('/grupos/{group}/planillas/{session}', [AttendanceController::class, 'save'])->whereNumber('session')->name('save');
        Route::get('/grupos/{group}/reportes', [AttendanceController::class, 'report'])->name('report');
        Route::get('/grupos/{group}/reportes/pdf', [AttendanceController::class, 'pdf'])->name('pdf');
        Route::get('/grupos/{group}/reportes/csv', [AttendanceController::class, 'csv'])->name('csv');
        Route::get('/grupos/{group}/justificaciones', [AttendanceAdministrationController::class, 'justifications'])->name('justifications');
        Route::post('/grupos/{group}/justificaciones', [AttendanceAdministrationController::class, 'submitJustification'])->name('justify');
        Route::middleware(AcademicAccess::class.':admin')->group(function () {
            Route::get('/configuracion/{period?}', [AttendanceAdministrationController::class, 'settings'])->name('settings');
            Route::post('/configuracion/{period}', [AttendanceAdministrationController::class, 'configure'])->name('configure');
            Route::post('/configuracion/{period}/calendario', [AttendanceAdministrationController::class, 'dayOff'])->name('day-off');
            Route::post('/grupos/{group}/justificaciones/{proof}', [AttendanceAdministrationController::class, 'review'])->whereNumber('proof')->name('review');
            Route::get('/grupos/{group}/justificaciones/{proof}/adjunto', [AttendanceAdministrationController::class, 'attachment'])->whereNumber('proof')->name('attachment');
            Route::post('/grupos/{group}/ajustes', [AttendanceAdministrationController::class, 'adjust'])->name('adjust');
        });
    });

    Route::get('/estadisticas', [StatisticsController::class, 'index'])->name('statistics.index');
    Route::get('/estadisticas/exportar/{format}', [StatisticsController::class, 'export'])->whereIn('format', ['pdf', 'csv'])->name('statistics.export');
    Route::post('/estadisticas/seguimiento/{enrollment}/{rule}', [StatisticsController::class, 'follow'])->whereNumber('enrollment')->name('statistics.follow');
    Route::post('/estadisticas/reglas/{year}', [StatisticsController::class, 'configure'])->middleware(AcademicAccess::class.':admin')->name('statistics.configure');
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
