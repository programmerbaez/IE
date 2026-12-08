<?php

use App\Models\AcademicYear;
use App\Models\User;
use App\Services\AuditOperation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ie:permiso-reapertura {usuario : Correo del administrador} {--por= : Correo del administrador responsable} {--revocar}', function () {
    $actor = User::where('email', $this->option('por'))->where('role', 'admin')->where('is_active', true)->first();
    $target = User::where('email', $this->argument('usuario'))->where('role', 'admin')->first();
    $year = AcademicYear::orderByDesc('is_current')->orderByDesc('year')->first();
    if (! $actor || ! $target || ! $year) {
        $this->error('Indica un administrador responsable activo y un administrador destinatario. Debe existir al menos un año lectivo.');

        return 1;
    }
    $grant = ! $this->option('revocar');
    AuditOperation::run($actor, null, 1, function () use ($target, $year, $grant): void {
        $target = $target->fresh();
        $previous = (bool) $target->can_reopen_academic_year;
        if ($previous !== $grant) {
            $target->forceFill(['can_reopen_academic_year' => $grant])->save();
            AuditOperation::record('users', $target->id, 'permission',
                ['can_reopen_academic_year' => $previous], ['can_reopen_academic_year' => $grant], $year);
        }
    });
    $this->info($grant ? 'Permiso concedido.' : 'Permiso revocado.');

    return 0;
})->purpose('Administra y audita el permiso excepcional para reabrir años lectivos');
