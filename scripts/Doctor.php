<?php

final class IeDoctor
{
    public static function port(): int
    {
        $port = getenv('IE_PORT');
        if ($port === false || $port === '') {
            return 8000;
        }

        return preg_match('/^[1-9][0-9]{0,4}$/D', $port) && (int) $port <= 65535 ? (int) $port : 0;
    }

    public static function assetsReady(): bool
    {
        $manifest = self::json('public/build/manifest.json');
        foreach (['resources/css/app.css', 'resources/js/app.js', 'resources/css/home.css', 'resources/js/home.js'] as $entry) {
            if (empty($manifest[$entry]['isEntry'])) {
                return false;
            }
        }
        foreach ($manifest as $chunk) {
            if (! is_array($chunk) || ! isset($chunk['file'])) {
                return false;
            }
            foreach (['imports', 'dynamicImports', 'css', 'assets'] as $group) {
                if (! is_array($chunk[$group] ?? [])) {
                    return false;
                }
                foreach ($chunk[$group] ?? [] as $item) {
                    if (! is_string($item) || (in_array($group, ['imports', 'dynamicImports'], true)
                        ? ! isset($manifest[$item]) : ! self::assetExists($item))) {
                        return false;
                    }
                }
            }
            if (! is_string($chunk['file']) || ! self::assetExists($chunk['file'])) {
                return false;
            }
        }

        return true;
    }

    private static function assetExists(string $file): bool
    {
        $path = 'public/build/'.$file;

        return ! str_contains($file, '..') && ! str_contains($file, "\0")
            && is_file($path) && is_readable($path) && @filesize($path) > 0;
    }

    private static function json(string $path): array
    {
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    private static function version(string $command): string
    {
        if (! function_exists('exec')) {
            return '';
        }
        @exec($command.' --version 2>&1', $lines, $status);
        if ($status === 0 && preg_match('/^(?:Composer version |v)?(\d+\.\d+\.\d+)/mi', implode("\n", $lines), $match)) {
            return $match[1];
        }

        return '';
    }

    public static function run(bool $installed = true, bool $dev = false, bool $build = false, bool $composer = false): int
    {
        $errors = [];
        $architecture = function_exists('php_uname') ? php_uname('m') : (PHP_INT_SIZE * 8).' bits';
        echo 'Entorno detectado: '.PHP_OS_FAMILY." $architecture · PHP ".PHP_VERSION." (no garantiza compatibilidad).\n";

        $lock = self::json('composer.lock');
        if (empty($lock['packages']) || ($dev && empty($lock['packages-dev']))) {
            $errors[] = 'Restaure composer.lock desde la distribución de IE.';
        }
        if (PHP_VERSION_ID < 80300 || PHP_VERSION_ID >= 80700) {
            $errors[] = 'Use PHP 8.3 a 8.6 según composer.lock.';
        }
        if (PHP_INT_SIZE < 8) {
            $errors[] = 'Instale PHP de 64 bits.';
        }
        if (! function_exists('proc_open')) {
            $errors[] = 'Habilite proc_open en php.ini para ejecutar procesos de IE.';
        }
        $extensions = ['pdo', 'pdo_sqlite', 'sqlite3', 'sodium', 'xml'];
        if ($dev) {
            $extensions[] = 'zip';
        }
        foreach ($dev ? ['packages', 'packages-dev'] : ['packages'] as $group) {
            foreach ($lock[$group] ?? [] as $package) {
                foreach ($package['require'] ?? [] as $name => $constraint) {
                    if (str_starts_with($name, 'ext-')) {
                        $extensions[] = substr($name, 4);
                    }
                }
            }
        }
        $missing = array_filter(array_unique($extensions), static fn (string $name): bool => ! extension_loaded($name));
        if ($missing) {
            $errors[] = 'Active en PHP CLI (php --ini): '.implode(', ', $missing).'.';
        }
        if (extension_loaded('pdo_sqlite')) {
            try {
                $memory = new PDO('sqlite::memory:');
                $sqlite = $memory->getAttribute(PDO::ATTR_SERVER_VERSION);
                echo "SQLite $sqlite\n";
                if (version_compare($sqlite, '3.27.0', '<')) {
                    $errors[] = 'Actualice SQLite a 3.27 o superior para las copias con VACUUM INTO.';
                }
                $memory->query("SELECT json_object('ie', 1)");
            } catch (Throwable) {
                $errors[] = 'Instale PDO SQLite con soporte JSON para los disparadores de auditoría.';
            }
        }

        $vendor = is_readable('vendor/autoload.php') && is_readable('vendor/composer/autoload_real.php')
            && is_readable('vendor/laravel/framework/src/Illuminate/Foundation/Application.php');
        if (! $vendor || $composer) {
            if (! str_starts_with(self::version('composer --no-plugins --no-scripts'), '2.')) {
                $errors[] = 'Instale Composer 2 en el PATH y habilite exec en PHP CLI.';
            }
            if ($installed && ! $vendor) {
                $errors[] = 'Dependencias incompletas. Ejecute composer install'.($dev ? '' : ' --no-dev').'.';
            }
        }

        $ready = self::assetsReady();
        if (! $ready || $build) {
            $packages = self::json('package-lock.json')['packages'] ?? [];
            if (empty($packages['node_modules/vite']['engines']['node']) || empty($packages['node_modules/concurrently']['engines']['node'])) {
                $errors[] = 'Restaure package-lock.json de IE para verificar los requisitos de Node.';
            }
            $node = self::version('node');
            $npm = self::version('npm');
            if (version_compare($node, '22.12.0', '<') || $npm === '') {
                $errors[] = 'Instale Node.js 22.12 o posterior con npm en el PATH (se recomienda Node 24 LTS) y habilite exec.';
            } elseif (version_compare($node, '22.13.0', '<')) {
                echo "Aviso: @laravel/multiplex opcional requiere Node.js 22.13 o posterior.\n";
            }
            if (! $ready && $installed) {
                $errors[] = 'Falta la compilación o está incompleta. Ejecute npm ci y npm run build.';
            }
        }

        $directories = ['storage', 'storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache', 'database'];
        if (! $installed) {
            $directories[] = '.';
        }
        if (! $ready || $build) {
            $directories[] = is_dir('public/build') ? 'public/build' : 'public';
        }
        foreach ($directories as $directory) {
            if (! is_dir($directory) || ! is_writable($directory)) {
                $errors[] = "Cree $directory y conceda escritura al usuario que ejecuta IE.";
            }
        }
        $space = function_exists('disk_free_space') ? @disk_free_space('.') : false;
        if ($space === false) {
            echo "Aviso: compruebe manualmente el espacio disponible.\n";
        } elseif ($space < 100 * 1024 * 1024) {
            $errors[] = 'Libere espacio: quedan menos de 100 MiB en el disco de IE.';
        } else {
            echo 'Espacio libre: '.floor($space / 1048576)." MiB.\n";
        }
        if ($installed) {
            self::installation($errors, $vendor && PHP_VERSION_ID >= 80300);
        }

        $port = self::port();
        if (! $port) {
            $errors[] = 'IE_PORT debe ser un entero entre 1 y 65535.';
        }
        $socket = $port && function_exists('stream_socket_client') ? @stream_socket_client("tcp://127.0.0.1:$port", $errno, $message, 0.3) : false;
        if ($socket) {
            fclose($socket);
            echo "Aviso: 127.0.0.1:$port está ocupado. Si no es IE, elija otro puerto con IE_PORT.\n";
        }
        foreach ($errors as $error) {
            echo "Error: $error\n";
        }
        echo $errors ? "Hay problemas por resolver.\n" : "Comprobaciones correctas.\n";

        return $errors ? 1 : 0;
    }

    /** @param  list<string>  $errors */
    private static function installation(array &$errors, bool $vendor): void
    {
        $content = @file_get_contents('.env');
        if ($content === false) {
            $errors[] = 'Falta .env o no se puede leer. Restaure su configuración original.';

            return;
        }
        if (! $vendor) {
            return;
        }
        try {
            require_once 'vendor/autoload.php';
            $env = Dotenv\Dotenv::parse($content);
        } catch (Throwable) {
            $errors[] = 'Revise la sintaxis de .env y la instalación de vendor.';

            return;
        }
        $key = $env['APP_KEY'] ?? '';
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }
        if (strlen((string) $key) !== 32) {
            $errors[] = 'APP_KEY inválida en .env. Restaure la clave original; solo en instalaciones nuevas use php artisan key:generate.';
        }
        if (($env['DB_CONNECTION'] ?? 'sqlite') !== 'sqlite' || ! empty($env['DB_URL'])) {
            $errors[] = 'Configure DB_CONNECTION=sqlite sin DB_URL en .env.';

            return;
        }
        $path = $env['DB_DATABASE'] ?? 'database/database.sqlite';
        if (str_contains($path, "\0") || str_contains($path, '://') || ! is_file($path)
            || ! is_readable($path) || ! is_writable($path) || ! is_writable(dirname($path))) {
            $errors[] = 'Compruebe DB_DATABASE y los permisos de lectura y escritura del archivo SQLite y su carpeta.';

            return;
        }
        if (! extension_loaded('pdo_sqlite')) {
            return;
        }
        try {
            $path = realpath($path);
            $flags = PDO::SQLITE_OPEN_READONLY;
            if (! is_file($path.'-wal')) {
                // Sin WAL activo, immutable evita crear archivos auxiliares al abrir una base en modo WAL.
                $uri = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode(str_replace('\\', '/', $path)));
                $path = 'file:'.(str_starts_with($uri, '/') ? '' : '/').$uri.'?immutable=1';
                $flags |= 0x40; // SQLITE_OPEN_URI
            } elseif (! is_file($path.'-shm')) {
                $errors[] = 'Cierre las conexiones SQLite y vuelva a comprobar las migraciones: WAL sin memoria compartida.';

                return;
            }
            $db = new PDO('sqlite:'.$path, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => $flags]);
            $applied = $db->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
            $files = glob('database/migrations/*.php');
            if (! $files) {
                $errors[] = 'Restaure las migraciones de IE en database/migrations.';
            } else {
                $expected = array_map(static fn (string $file): string => basename($file, '.php'), $files);
                sort($applied);
                if ($expected !== $applied) {
                    $errors[] = 'Las migraciones no coinciden. Prepare la actualización con la versión original antes de aplicar la nueva.';
                }
            }
        } catch (Throwable) {
            $errors[] = 'No se pudieron leer las migraciones. Revise la base SQLite y ejecute php artisan migrate:status.';
        }
    }
}
