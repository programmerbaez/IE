<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;

class BackupSnapshot
{
    public function targets(): array
    {
        $database = config('database.connections.sqlite.database');
        foreach (['local', 'public'] as $disk) {
            if (config("filesystems.disks.{$disk}.driver") !== 'local') {
                throw new RuntimeException('Los documentos deben estar en discos locales.');
            }
        }
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')
            || ! is_string($database) || ! str_starts_with($database, '/') || is_link($database)) {
            throw new RuntimeException('Se requiere SQLite local con DB_DATABASE absoluto y sin DB_URL.');
        }

        $targets = [
            'database.sqlite' => $database,
            'private' => config('filesystems.disks.local.root'),
            'public' => config('filesystems.disks.public.root'),
            'institution' => config('backup.state').'/institution',
        ];
        self::checkPaths($targets);

        return $targets;
    }

    public static function checkPaths(array $targets): void
    {
        $paths = [config('backup.root'), config('backup.state'), public_path()];
        unset($targets['institution']);
        $resolved = [];
        foreach (array_merge($paths, array_values($targets)) as $path) {
            $path = rtrim($path, '/');
            if (! str_starts_with($path, '/') || str_contains($path, '//') || preg_match('~/(?:\.|\.\.)(?:/|$)~', $path)) {
                throw new RuntimeException('Se requieren rutas absolutas sin segmentos relativos.');
            }
            for ($part = $path; $part !== '/'; $part = dirname($part)) {
                if (is_link($part)) {
                    throw new RuntimeException('Los destinos de respaldo no admiten enlaces.');
                }
            }
            $path = mb_strtolower(realpath($path) ?: $path).'/';
            foreach ($resolved as $other) {
                if (str_starts_with($other, $path) || str_starts_with($path, $other)) {
                    throw new RuntimeException('Las rutas de datos y respaldos no deben coincidir ni estar anidadas.');
                }
            }
            $resolved[] = $path;
        }
    }

    public function capture(string $directory): string
    {
        $targets = $this->targets();
        $database = $targets['database.sqlite'];
        $writer = DB::connection()->getPdo();
        if ($writer->inTransaction() || realpath($database) !== realpath($writer->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'])) {
            throw new RuntimeException('La conexión SQLite no está disponible para respaldo.');
        }

        // La reserva IMMEDIATE cubre también la lectura de adjuntos. VACUUM requiere otra conexión.
        $writer->exec('BEGIN IMMEDIATE');
        try {
            $reader = new PDO('sqlite:'.$database);
            $reader->prepare('VACUUM INTO ?')->execute([$directory.'/database.sqlite']);
            unset($reader);
            foreach (['private', 'public'] as $disk) {
                $this->copyTree($targets[$disk], $directory.'/'.$disk);
            }
            $this->saveInstitution($directory.'/institution');
        } finally {
            $writer->exec('ROLLBACK');
        }

        $snapshot = new PDO('sqlite:'.$directory.'/database.sqlite');
        $snapshot->exec('PRAGMA secure_delete=ON');
        self::clearTransientData($snapshot);
        unset($snapshot);

        return $this->validate($directory.'/database.sqlite', $directory.'/private');
    }

    public static function clearTransientData(PDO $pdo): void
    {
        $pdo->beginTransaction();
        foreach (['sessions', 'password_reset_tokens', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'] as $table) {
            $pdo->exec("DELETE FROM {$table}");
        }
        $pdo->exec('UPDATE users SET remember_token = NULL WHERE remember_token IS NOT NULL');
        $pdo->commit();
    }

    private function copyTree(string $source, string $destination): void
    {
        if (is_link($source)) {
            throw new RuntimeException('El almacenamiento contiene enlaces simbólicos.');
        }
        File::ensureDirectoryExists($destination, 0700);
        if (! file_exists($source)) {
            return;
        }
        foreach (new \FilesystemIterator($source) as $file) {
            $name = $file->getFilename();
            if ($file->isLink()) {
                throw new RuntimeException('El almacenamiento contiene enlaces simbólicos.');
            }
            if (in_array($name, ['.DS_Store', 'node_modules', 'vendor', 'cache', 'tmp', '.env'], true)
                || preg_match('/(?:\.tmp|\.part|~)$/i', $name)) {
                continue;
            }
            $path = $destination.'/'.$name;
            if ($file->isDir()) {
                $this->copyTree($file->getPathname(), $path);
            } elseif (! $file->isFile() || stat($file->getPathname())['nlink'] !== 1 || ! copy($file->getPathname(), $path)
                || ! hash_equals(hash_file('sha256', $file->getPathname()), hash_file('sha256', $path))) {
                throw new RuntimeException('No se pudo copiar un recurso institucional.');
            }
        }
    }

    public function validate(string $database, string $private): string
    {
        $db = new PDO('sqlite:'.$database, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $db->exec('PRAGMA trusted_schema=OFF');
        if ($db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']
            || $db->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('Falló la comprobación de integridad o de claves externas.');
        }
        foreach ($db->query('SELECT attachment FROM attendance_justifications WHERE attachment IS NOT NULL') as $row) {
            $path = $private.'/'.$row['attachment'];
            if (! is_file($path) || ! str_starts_with(realpath($path), realpath($private).'/')) {
                throw new RuntimeException('Falta un adjunto de asistencia.');
            }
        }
        $migrations = $db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
        $files = array_filter(scandir(database_path('migrations')), fn (string $file): bool => str_ends_with($file, '.php'));
        $expected = array_map(fn (string $file): string => basename($file, '.php'), array_values($files));
        if ($migrations !== $expected) {
            throw new RuntimeException('Las migraciones no corresponden a esta versión de IE.');
        }
        $schema = $db->query("SELECT type,name,sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type,name")->fetchAll(PDO::FETCH_NUM);

        return end($migrations).':'.hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));
    }

    private function saveInstitution(string $directory): void
    {
        File::ensureDirectoryExists($directory, 0700);
        $this->loadInstitution();
        $logo = config('school.logo');
        $file = null;
        if ($logo && preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(png|webp|svg|jpe?g)$~D', $logo, $matches)) {
            $source = config('school.restored') ? config('backup.state').'/institution/'.$logo : public_path($logo);
            $file = 'logo.'.$matches[1];
            if (is_link($source) || ! is_file($source) || ! copy($source, $directory.'/'.$file)) {
                throw new RuntimeException('Revise el archivo SCHOOL_LOGO antes de crear la copia.');
            }
        }
        $json = json_encode(['institution' => config('school.institution'), 'logo' => $file], JSON_THROW_ON_ERROR);
        if (file_put_contents($directory.'/school.json', $json) !== strlen($json)) {
            throw new RuntimeException('No se pudo guardar la configuración institucional.');
        }
    }

    public function loadInstitution(): void
    {
        $directory = config('backup.state').'/institution';
        if (is_file($directory.'/school.json')) {
            $school = $this->institution($directory);
            config(['school.institution' => $school['institution'], 'school.logo' => $school['logo'], 'school.restored' => true]);
        }
    }

    public function institution(string $directory): array
    {
        $school = json_decode(file_get_contents($directory.'/school.json'), true, 4);
        if (! is_string($school['institution'] ?? null) || ! array_key_exists('logo', $school)
            || ($school['logo'] !== null && (! is_string($school['logo'])
                || ! preg_match('/\Alogo\.(png|webp|svg|jpe?g)\z/', $school['logo'])
                || ! is_file($directory.'/'.$school['logo'])))) {
            throw new RuntimeException('La configuración institucional está incompleta.');
        }

        return $school;
    }
}
