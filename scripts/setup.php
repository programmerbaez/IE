<?php

use Dotenv\Dotenv;

if (PHP_SAPI !== 'cli' || PHP_VERSION_ID < 80300) {
    echo "Ejecute el instalador con PHP 8.3 CLI o posterior.\n";
    exit(1);
}

if (! chdir(dirname(__DIR__))) {
    exit(1);
}
require_once 'scripts/Doctor.php';

const UPDATE_STATE = 'storage/framework/ie-update.json';
const INSTALL_STATE = 'storage/framework/ie-install.json';
const DOWN = 'storage/framework/down';

function ensureSetup(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, $message.PHP_EOL);
        if (is_file(DOWN)) {
            fwrite(STDERR, "IE sigue en mantenimiento. Consulte Recuperación en README.md antes de reabrir.\n");
        }
        exit(1);
    }
}

/** @param list<string> $command */
function executeStep(array $command): void
{
    echo '→ '.implode(' ', array_slice($command, $command[0] === PHP_BINARY ? 1 : 0)).PHP_EOL;
    if (PHP_OS_FAMILY === 'Windows' && in_array($command[0], ['composer', 'npm'], true)) {
        $command = ['cmd.exe', '/d', '/c', ...$command];
    }
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
    ensureSetup(is_resource($process) && proc_close($process) === 0, 'Falló el paso anterior. Corrija el problema antes de continuar.');
}

function artisanStep(string ...$arguments): void
{
    executeStep([PHP_BINARY, 'artisan', ...$arguments, '--no-interaction']);
}

function databaseFingerprint(string $database): string
{
    clearstatcache();
    ensureSetup(is_file($database) && ! is_link($database) && ! file_exists($database.'-journal'),
        'Compruebe la base original y cierre las conexiones SQLite.');
    $main = hash_file('sha256', $database);
    $wal = file_exists($database.'-wal') && filesize($database.'-wal') !== 0 ? hash_file('sha256', $database.'-wal') : '';
    ensureSetup($main !== false && $wal !== false, 'No se pudo verificar SQLite.');

    return $main.':'.$wal;
}

function dependenciesMatch(bool $dev): bool
{
    if (! is_file('vendor/autoload.php') || ! is_file('vendor/composer/autoload_real.php')
        || ! is_file('vendor/laravel/framework/src/Illuminate/Foundation/Application.php')) {
        return false;
    }
    $installed = json_decode((string) @file_get_contents('vendor/composer/installed.json'), true);
    $packages = array_column($installed['packages'] ?? [], null, 'name');
    $lock = json_decode((string) file_get_contents('composer.lock'), true);
    foreach ($dev ? ['packages', 'packages-dev'] : ['packages'] as $group) {
        foreach ($lock[$group] as $expected) {
            $actual = $packages[$expected['name']] ?? null;
            if (! $actual || $actual['version'] !== $expected['version']
                || ($actual['source']['reference'] ?? null) !== ($expected['source']['reference'] ?? null)
                || ! is_dir('vendor/'.$expected['name'])) {
                return false;
            }
        }
    }

    return true;
}

/** @return array{string, bool} */
function environmentForSetup(bool $update): array
{
    require_once 'vendor/autoload.php';
    $new = ! file_exists('.env');
    $default = 'database/database.sqlite';
    ensureSetup(! $new || (! $update && (! is_file($default) || filesize($default) === 0) && ! array_diff(glob('database/*.sqlite*'), [$default])
        && ! is_dir('storage/app/backups')), 'Falta .env en una instalación existente. Recupere el original y su APP_KEY.');
    $source = $new ? '.env.example' : '.env';
    $text = file_get_contents($source);
    ensureSetup($text !== false && ! is_link($source), 'Revise el archivo de entorno y sus permisos.');
    try {
        $env = Dotenv::parse($text);
    } catch (Throwable) {
        ensureSetup(false, 'La sintaxis de .env no es válida.');
    }
    ensureSetup(($env['DB_CONNECTION'] ?? 'sqlite') === 'sqlite' && empty($env['DB_URL'])
        && ! isset($env['APP_CONFIG_CACHE']) && ! isset($env['LARAVEL_STORAGE_PATH'])
        && ($env['APP_MAINTENANCE_DRIVER'] ?? 'file') === 'file', 'Se requiere SQLite sin DB_URL y mantenimiento de tipo file.');
    $database = $env['DB_DATABASE'] ?? $default;
    ensureSetup(! isset($env['DB_DATABASE']) || (preg_match('~^(?:/|[A-Za-z]:[/\\\\])~', $database) && is_file($database)),
        'Para una ubicación personalizada indique en DB_DATABASE una ruta absoluta a un archivo existente.');
    ensureSetup(! is_link($database) && is_writable(dirname($database))
        && (! file_exists($database) || (is_file($database) && is_writable($database))), 'Revise la ubicación y permisos de SQLite.');
    $fresh = ! file_exists($database) || filesize($database) === 0;
    ensureSetup(! $fresh || (! is_file('storage/app/backup-control/operations.jsonl') && ! is_dir('storage/app/backups')
        && ! array_diff(glob('database/*.sqlite*'), [$default])), 'Hay indicios de datos anteriores. Recupere SQLite antes de instalar.');
    ensureSetup(! $fresh || (! $update && ! file_exists($database.'-wal') && ! file_exists($database.'-journal')),
        'Falta la base original o hay archivos SQLite pendientes de recuperación.');
    $key = $env['APP_KEY'] ?? '';
    $bytes = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
    $valid = strlen((string) $bytes) === 32;
    $count = preg_match_all('/^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=/m', $text);
    ensureSetup($count <= 1, 'Hay varias definiciones de APP_KEY; resuélvalas antes de continuar.');
    if (! $valid) {
        ensureSetup($fresh && ! is_dir('storage/app/backups') && $key === '',
            'APP_KEY ausente o inválida. Recupere la clave original. Solo en una instalación nueva deje APP_KEY vacía.');
        $line = 'APP_KEY=base64:'.base64_encode(random_bytes(32));
        $text = $count ? preg_replace('/^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=[^\r\n]*/m', $line, $text)
            : rtrim($text, "\r\n").PHP_EOL.$line.PHP_EOL;
    }
    if ($new || ! $valid) {
        $temp = tempnam('.', '.ie-');
        ensureSetup($temp && file_put_contents($temp, $text) === strlen($text) && rename($temp, '.env'),
            'No se pudo guardar .env; revise los permisos.');
    }

    return [$database, $fresh];
}

$action = $argv[1] ?? '';
$options = array_slice($argv, 2);
$update = $action === 'update';
$prepare = in_array('--prepare', $options, true);
$apply = in_array('--apply', $options, true);
$build = in_array('--build', $options, true);
$dev = in_array('--dev', $options, true) || is_dir('vendor/phpunit/phpunit');
ensureSetup(in_array($action, ['install', 'update'], true)
    && ! array_diff($options, ['--prepare', '--apply', '--build', '--dev'])
    && (! $prepare && ! $apply || $update && $prepare !== $apply),
    'Uso: php scripts/setup.php install|update [--prepare|--apply] [--dev] [--build]');
ensureSetup(! $update || PHP_OS_FAMILY !== 'Windows',
    'No se modificó IE: la copia obligatoria de la fase 01 requiere almacenamiento POSIX. Windows nativo no está habilitado para actualizar.');
foreach (['APP_KEY', 'APP_CONFIG_CACHE', 'APP_BASE_PATH', 'APP_ENV', 'APP_MAINTENANCE_DRIVER', 'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'LARAVEL_STORAGE_PATH'] as $name) {
    ensureSetup(getenv($name) === false, "Retire la variable externa $name para operar exclusivamente con el .env de IE.");
}
ensureSetup(! is_file('bootstrap/cache/config.php'), 'Ejecute php artisan config:clear con la versión original antes de continuar.');
ensureSetup(! is_file('public/hot'), 'Detenga Vite y retire public/hot antes de continuar.');
$lock = @fopen('storage/framework/ie-server.lock', 'c+');
ensureSetup($lock && flock($lock, LOCK_EX | LOCK_NB), 'Detenga IE con stop y compruebe los permisos de storage/framework.');
ensureSetup(! file_exists('storage/app/backup-control/restore.json'), 'Complete ie:backup:recover antes de continuar.');
if ($apply) {
    $state = json_decode((string) @file_get_contents(UPDATE_STATE), true);
    ensureSetup(is_file(DOWN) && is_file('storage/framework/maintenance.php') && is_file('.env') && ($state['env'] ?? null) === hash_file('sha256', '.env')
        && ($state['down'] ?? null) === hash_file('sha256', DOWN), 'Falta la preparación o cambió .env o el mantenimiento. No se aplicó la actualización.');
    ensureSetup(isset($state['path'], $state['sqlite']) && databaseFingerprint($state['path']) === $state['sqlite'],
        'SQLite cambió después del respaldo. Verifique los datos antes de recuperar la instalación.');
} else {
    ensureSetup(! file_exists(UPDATE_STATE) && ! file_exists(DOWN), 'Mantenimiento o actualización en curso. Revise el estado antes de continuar.');
}

$composer = $update || ! is_file('composer.lock') || ! dependenciesMatch($dev);
ensureSetup(IeDoctor::run(false, $dev, $build, $composer) === 0, 'Instale los requisitos indicados y vuelva a intentarlo.');
if ($update && ! $apply) {
    ensureSetup(dependenciesMatch($dev) && IeDoctor::run() === 0, 'Prepare la copia con el código, dependencias y esquema de la versión original.');
    [$database] = environmentForSetup(true);
    artisanStep('down', '--render=errors::503');
    ensureSetup(is_file(DOWN) && is_file('storage/framework/maintenance.php'), 'No se pudo confirmar el mantenimiento.');
    artisanStep('ie:backup');
    $state = ['env' => hash_file('sha256', '.env'), 'down' => hash_file('sha256', DOWN),
        'path' => $database, 'sqlite' => databaseFingerprint($database)];
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    ensureSetup(file_put_contents(UPDATE_STATE, $json, LOCK_EX) === strlen($json), 'No se pudo registrar la preparación.');
    if ($prepare) {
        echo "Copia verificada y sitio cerrado. Conserve el UUID. Instale el código nuevo y ejecute update --apply.\n";
        exit(0);
    }
}
if ($composer) {
    $flags = $dev ? [] : ['--no-dev'];
    executeStep(['composer', 'check-platform-reqs', '--lock', ...$flags]);
    executeStep(['composer', 'install', '--no-interaction', '--prefer-dist', '--optimize-autoloader', ...$flags]);
}
[$database, $fresh] = environmentForSetup($update);
if ($build || ! IeDoctor::assetsReady()) {
    executeStep(['npm', 'ci', '--include=dev', '--ignore-scripts']);
    executeStep(['npm', 'run', 'build']);
    ensureSetup(IeDoctor::assetsReady(), 'La compilación de Vite está incompleta.');
}
if ($update) {
    ensureSetup($state['path'] === $database && databaseFingerprint($database) === $state['sqlite']
        && $state['env'] === hash_file('sha256', '.env'), 'Cambió la instalación. No se migró SQLite.');
} elseif (is_file(INSTALL_STATE)) {
    $initial = json_decode(file_get_contents(INSTALL_STATE), true);
    ensureSetup(is_file($database) && ($initial['env'] ?? null) === hash_file('sha256', '.env')
        && ($initial['inode'] ?? null) === fileinode($database) && ($initial['path'] ?? null) === $database,
        'No coincide la instalación inicial interrumpida. Revise SQLite y .env.');
    $db = new PDO('sqlite:'.$database, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()) {
        ensureSetup(! $db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn(), 'No se reanudará la instalación: ya existen usuarios.');
    }
    unset($db);
    $fresh = true;
}
if ($fresh || $update) {
    if (! file_exists($database)) {
        $file = fopen($database, 'x');
        ensureSetup($file !== false, 'No se pudo crear SQLite.');
        fclose($file);
    }
    if ($fresh && ! is_file(INSTALL_STATE)) {
        $initial = json_encode(['env' => hash_file('sha256', '.env'), 'inode' => fileinode($database), 'path' => $database], JSON_THROW_ON_ERROR);
        ensureSetup(file_put_contents(INSTALL_STATE, $initial, LOCK_EX) === strlen($initial), 'No se pudo registrar la instalación inicial.');
    }
    artisanStep('migrate', '--force', '--realpath', '--path=database/migrations');
} else {
    echo "Reparación: la base existente no se migra. Para cambiar el esquema use update.\n";
}
ensureSetup(IeDoctor::run() === 0, 'Diagnóstico final fallido.');
if ($update) {
    artisanStep('ie:backup');
    artisanStep('up');
    ensureSetup(unlink(UPDATE_STATE), 'Actualización completada; revise el marcador de actualización.');
    echo "Actualización completada.\n";
} else {
    if ($fresh) {
        ensureSetup(unlink(INSTALL_STATE), 'Revise el marcador de instalación antes de crear usuarios.');
    }
    if ($fresh && stream_isatty(STDIN)) {
        executeStep([PHP_BINARY, 'artisan', 'ie:admin-inicial']);
    } elseif ($fresh) {
        echo "Cree su primer administrador con php artisan ie:admin-inicial.\n";
    }
    echo "Instalación comprobada. Inicie IE con start.sh o start.bat.\n";
}
