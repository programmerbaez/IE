<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2 || ! str_ends_with(strtolower($argv[1]), '.zip')) {
    fwrite(STDERR, "Uso: php scripts/package.php /ruta/nueva.zip\n");
    exit(1);
}

$root = dirname(__DIR__);
$destination = $argv[1];

function distributionFile(string $root, string $path): string
{
    $source = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
    if (str_contains($path, '\\') || realpath($source) !== $source || ! is_file($source) || ! is_readable($source)) {
        throw new RuntimeException("Archivo ausente, ilegible o no seguro: {$path}");
    }

    return $source;
}

try {
    if (! class_exists(ZipArchive::class)) {
        throw new RuntimeException('Se requiere la extensión PHP zip.');
    }
    if (file_exists($destination) || is_link($destination)) {
        throw new RuntimeException("El destino ya existe: {$destination}");
    }

    $git = proc_open(['git', 'ls-files', '-z'], [1 => ['pipe', 'w']], $pipes, $root);
    if (! is_resource($git)) {
        throw new RuntimeException('No se pudo ejecutar Git.');
    }
    $tracked = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($git) !== 0 || ! $tracked) {
        throw new RuntimeException('No se pudieron listar los archivos de Git.');
    }

    $files = [];
    foreach (explode("\0", $tracked) as $path) {
        if (preg_match('~(?:^|/)(?:\.env[^/]*|AGENTS\.md|CLAUDE\.md|vendor|node_modules|tests)(?:/|$)~i', $path) && $path !== '.env.example') {
            continue;
        }
        if (in_array($path, [
            '.env.example', '.npmrc', 'README.md', 'artisan', 'composer.json', 'composer.lock',
            'package.json', 'package-lock.json', 'postcss.config.js', 'tailwind.config.js', 'vite.config.js',
            'bootstrap/app.php', 'bootstrap/providers.php', 'bootstrap/cache/.gitignore', 'database/.gitignore',
            'public/.htaccess', 'public/favicon.ico', 'public/index.php', 'public/robots.txt',
        ], true) || preg_match('~^(?:(?:app|config|lang|resources|routes)/.+|database/(?:factories|migrations|seeders)/.+\.php|storage/(?:[^/]+/)*\.gitignore)$~D', $path)) {
            $files[$path] = true;
        }
    }

    foreach ([
        'doctor.php', 'install.sh', 'install.bat', 'install.ps1', 'start.sh', 'start.bat',
        'stop.sh', 'stop.bat', 'update.sh', 'update.ps1', 'update.bat',
        'scripts/Doctor.php', 'scripts/setup.php', 'scripts/server.php', 'scripts/package.php',
    ] as $path) {
        $files[$path] = true;
    }

    $manifestPath = 'public/build/manifest.json';
    $manifest = json_decode(file_get_contents(distributionFile($root, $manifestPath)), true, 512, JSON_THROW_ON_ERROR);
    require_once distributionFile($root, 'scripts/Doctor.php');
    $workingDirectory = getcwd();
    if ($workingDirectory === false || ! chdir($root)) {
        throw new RuntimeException('No se pudo acceder al directorio del proyecto.');
    }
    if (! IeDoctor::assetsReady()) {
        throw new RuntimeException('Manifiesto o recursos de Vite incompletos o inválidos.');
    }
    if (! chdir($workingDirectory)) {
        throw new RuntimeException('No se pudo restaurar el directorio de trabajo.');
    }
    $files[$manifestPath] = true;
    foreach ($manifest as $chunk) {
        foreach ([$chunk['file'] ?? null, ...($chunk['css'] ?? []), ...($chunk['assets'] ?? [])] as $asset) {
            if (! is_string($asset) || ! preg_match('~^assets/(?:[\w-]+/)*[\w-]+[\w.-]*$~D', $asset)) {
                throw new RuntimeException('Ruta de recurso inválida en el manifiesto de Vite.');
            }
            $files['public/build/'.$asset] = true;
        }
    }

    foreach ($files as $path => $_) {
        $files[$path] = distributionFile($root, $path);
    }

    $zip = new ZipArchive;
    if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException("No se pudo crear: {$destination}");
    }
    foreach ($files as $path => $source) {
        $entry = 'IE/'.$path;
        if (! $zip->addFile($source, $entry)) {
            throw new RuntimeException("No se pudo añadir: {$path}");
        }
        if (str_ends_with($path, '.sh') && ! $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100755 << 16)) {
            throw new RuntimeException("No se pudieron establecer permisos: {$path}");
        }
    }
    if (! $zip->close()) {
        throw new RuntimeException('No se pudo finalizar el ZIP.');
    }
    echo "ZIP creado: {$destination}\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
