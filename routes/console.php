<?php

use App\Models\AcademicYear;
use App\Models\User;
use App\Services\AuditOperation;
use App\Services\BackupService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('ie:admin-inicial', function (): int {
    if (User::exists() || ! $this->input->isInteractive()) {
        $this->error('Se requiere una terminal interactiva y una instalación sin usuarios.');

        return 1;
    }
    $email = strtolower(trim((string) $this->ask('Correo del primer administrador')));
    $password = (string) $this->secret('Contraseña (12 a 72 bytes)', false);
    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12 || strlen($password) > 72
        || $password !== $this->secret('Confirme la contraseña', false)) {
        $this->error('Correo o contraseña no válidos. Vuelva a ejecutar php artisan ie:admin-inicial.');

        return 1;
    }
    DB::transaction(function () use ($email, $password): void {
        if (User::exists()) {
            throw new RuntimeException('Ya hay usuarios en esta instalación.');
        }
        User::forceCreate(['name' => 'Administración', 'email' => $email, 'role' => 'admin', 'is_active' => true, 'password' => $password]);
    });
    $this->info('Administrador creado. Ya puede iniciar sesión.');

    return 0;
})->purpose('Crea el primer administrador sin cargar datos de demostración');

Artisan::command('ie:doctor {--dev} {--build}', function (): int {
    require_once base_path('scripts/Doctor.php');

    return IeDoctor::run(true, $this->option('dev'), $this->option('build'));
})->purpose('Diagnostica los requisitos y la instalación de IE');

Artisan::command('ie:backup {--scheduled}', function (BackupService $backups): int {
    $scheduled = $this->option('scheduled');
    $this->info('Copia verificada: '.$backups->create($scheduled ? 'scheduled' : 'manual'));
    if ($scheduled) {
        $this->info('Copias eliminadas: '.$backups->prune());
    }

    return 0;
})->purpose('Crea una copia cifrada de IE');

Artisan::command('ie:backup:list', function (BackupService $backups): void {
    $this->table(['ID', 'Bytes', 'Fecha local'], $backups->listing());
})->purpose('Lista las copias disponibles');

Artisan::command('ie:backup:verify {id}', function (BackupService $backups): void {
    $manifest = $backups->verify($this->argument('id'));
    $this->info("Copia verificada: {$manifest['id']} · IE {$manifest['ie_version']} · {$manifest['created_at']}");
})->purpose('Verifica autenticidad, archivos y base de datos');

Artisan::command('ie:backup:restore {id} {--confirm=}', function (BackupService $backups): int {
    $id = $this->argument('id');
    $preview = $backups->prepare($id);
    $this->info('Copia previa: '.$preview['safety']);
    $answer = $this->option('confirm') ?? $this->ask("Escriba RESTAURAR para reemplazar los datos por {$id}");
    if ($answer !== 'RESTAURAR') {
        $this->error('Restauración cancelada.');

        return 1;
    }
    $backups->restore($id, $preview['token']);
    $this->info('Restauración completada.');

    return 0;
})->purpose('Valida y restaura una copia con confirmación explícita');

Artisan::command('ie:backup:recover', function (BackupService $backups): void {
    $backups->recover();
    $this->info('Recuperación finalizada.');
})->purpose('Resuelve una restauración interrumpida');

Artisan::command('ie:backup:prune', function (BackupService $backups): void {
    $this->info('Copias eliminadas: '.$backups->prune());
})->purpose('Aplica la política de conservación');

Schedule::command('ie:backup --scheduled')->everyMinute()->when(function (): bool {
    $settings = app(BackupService::class)->settings();

    return $settings['enabled'] && $settings['time'] === now()->format('H:i');
});

Artisan::command('ie:password-recovery:prune', function (): void {
    $count = DB::table('password_reset_codes')
        ->where('expires_at', '<', now()->subDay())
        ->orWhereNotNull('used_at')
        ->orWhereNotNull('revoked_at')
        ->delete();
    $this->info("Recovery challenges pruned: {$count}");
})->purpose('Removes expired and consumed password recovery challenges');

Schedule::command('ie:password-recovery:prune')->daily();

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
