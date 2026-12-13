<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

$action = $argv[1] ?? '';
if (! in_array($action, ['start', 'stop'], true)) {
    fail('Uso: php scripts/server.php start|stop');
}

$root = dirname(__DIR__);
$directory = $root.'/storage/framework';
$state = $directory.'/ie-server.running';
$lock = @fopen($directory.'/ie-server.lock', 'c+');
if (! $lock) {
    fail('No se pudo abrir el bloqueo. Comprueba los permisos de storage/framework.');
}

if (! flock($lock, LOCK_EX | LOCK_NB, $busy)) {
    if (! $busy) {
        fail('No se pudo bloquear storage/framework/ie-server.lock.');
    }

    $token = @file_get_contents($state);
    if (! $token || ! preg_match('/^[a-f0-9]{32}$/D', $token)) {
        fail('Otra operación está en curso. Inténtalo de nuevo en unos segundos.');
    }
    if ($action === 'start') {
        fail('El servidor ya está en ejecución.');
    }

    $request = $directory.'/ie-server.stop-'.$token;
    if (! @touch($request)) {
        fail('No se pudo solicitar el cierre del servidor.');
    }
    for ($attempt = 0; $attempt < 100; $attempt++) {
        usleep(100000);
        if (@file_get_contents($state) !== $token || flock($lock, LOCK_EX | LOCK_NB)) {
            @unlink($request);
            echo "Servidor detenido.\n";
            exit(0);
        }
    }
    fail('No se pudo confirmar el cierre. Revisa la terminal del servidor.');
}

if (is_file($state)) {
    unlink($state);
}
if ($action === 'stop') {
    echo "No hay ningún servidor activo.\n";
    exit(0);
}

if (is_file($directory.'/down') || is_file($directory.'/ie-update.json')) {
    fail('IE está en mantenimiento. Complete la actualización antes de iniciar.');
}
require_once __DIR__.'/Doctor.php';
$port = IeDoctor::port();
if (! $port) {
    fail('IE_PORT debe ser un entero entre 1 y 65535.');
}
$address = '127.0.0.1:'.$port;
$router = $root.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
if (! is_file($router) || ! is_file($root.'/public/index.php')) {
    fail('No se encontró Laravel. Completa la instalación antes de iniciar el servidor.');
}
if (! function_exists('proc_open')) {
    fail('Se necesita proc_open habilitado en PHP.');
}

$socket = @stream_socket_server('tcp://'.$address, $errno, $error, STREAM_SERVER_BIND);
if (! $socket) {
    fail("El puerto {$port} está ocupado o no está disponible. Prueba otro con IE_PORT.");
}
fclose($socket);

$stopping = false;
$stop = static function (int $signal) use (&$stopping): void {
    $stopping = true;
};
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler($stop);
} elseif (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, $stop);
    pcntl_signal(SIGTERM, $stop);
}

$token = bin2hex(random_bytes(16));
$request = $directory.'/ie-server.stop-'.$token;
if (@file_put_contents($state, $token) !== strlen($token)) {
    fail('No se pudo guardar el estado del servidor en storage/framework.');
}

$process = null;
$result = 0;
try {
    putenv('PHP_CLI_SERVER_WORKERS');
    $process = proc_open(
        [PHP_BINARY, '-S', $address, $router],
        [STDIN, STDOUT, STDERR],
        $pipes,
        $root.'/public'
    );
    if (! $process) {
        throw new RuntimeException('No se pudo iniciar PHP.');
    }

    usleep(300000);
    if (! $stopping && proc_get_status($process)['running']) {
        echo "Servidor local: http://{$address} (Ctrl+C para detener)\n";
    }
    while (! $stopping && ! is_file($request)) {
        if (! proc_get_status($process)['running']) {
            fwrite(STDERR, "PHP se detuvo inesperadamente. Comprueba el puerto {$port} y los mensajes anteriores.\n");
            $result = 1;
            break;
        }
        usleep(100000);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    $result = 1;
} finally {
    if (is_resource($process)) {
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
        proc_close($process);
    }
    @unlink($state);
    @unlink($request);
}
exit($result);
