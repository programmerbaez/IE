<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BackupService
{
    public function __construct(
        private BackupLock $lock,
        private BackupSnapshot $snapshot,
        private BackupArchive $archive,
        private BackupRestore $installer,
    ) {}

    public function settings(): array
    {
        $file = config('backup.state').'/settings.json';

        return is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)
            : ['folder' => 'local', 'enabled' => false, 'time' => '02:00', 'keep' => 10];
    }

    public function configure(array $settings): void
    {
        $this->lock->run(function () use ($settings): void {
            $settings = validator($settings, [
                'folder' => ['required', 'regex:/\A[a-zA-Z0-9_-]{1,64}\z/'],
                'enabled' => ['required', 'boolean'], 'time' => ['required', 'date_format:H:i'],
                'keep' => ['required', 'integer', 'between:1,365'],
            ])->validate();
            $this->folder($settings['folder']);
            File::replace(config('backup.state').'/settings.json', json_encode($settings, JSON_THROW_ON_ERROR), 0600);
        });
    }

    private function folder(?string $name = null): string
    {
        $name ??= $this->settings()['folder'];
        $root = rtrim(config('backup.root'), '/');
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $name) || ! str_starts_with($root, '/') || is_link($root)) {
            throw new RuntimeException('Carpeta de copias no válida.');
        }
        File::ensureDirectoryExists($root, 0700);
        $root = realpath($root);
        foreach ([public_path(), config('backup.state'), config('filesystems.disks.local.root'), config('filesystems.disks.public.root')] as $protected) {
            $protected = realpath($protected) ?: $protected;
            if (str_starts_with($root.'/', $protected.'/') || str_starts_with($protected.'/', $root.'/')) {
                throw new RuntimeException('La carpeta de copias debe estar fuera del contenido respaldado y de public.');
            }
        }
        $folder = $root.'/'.$name;
        if (is_link($folder)) {
            throw new RuntimeException('No se admiten enlaces en el destino.');
        }
        File::ensureDirectoryExists($folder, 0700);

        return $folder;
    }

    private function path(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Identificador no válido.');
        }
        $file = $this->folder().'/'.$id.'.ieb';
        if (is_link($file) || ! is_file($file)) {
            throw new RuntimeException('La copia no está disponible.');
        }

        return $file;
    }

    public function listing(): array
    {
        $rows = [];
        foreach (new \FilesystemIterator($this->folder()) as $file) {
            $id = $file->getBasename('.ieb');
            if ($file->getExtension() === 'ieb' && Str::isUuid($id) && ! $file->isLink() && $file->isFile()) {
                $rows[] = ['id' => $id, 'size' => $file->getSize(), 'created_at' => Carbon::createFromTimestamp($file->getMTime(), config('app.timezone'))];
            }
        }
        usort($rows, fn (array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);

        return $rows;
    }

    private function staged(Closure $operation): mixed
    {
        $directory = config('backup.state').'/work-'.Str::uuid();
        File::makeDirectory($directory, 0700);
        try {
            return $operation($directory);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function create(string $kind = 'manual'): string
    {
        return $this->lock->run(function () use ($kind): string {
            $id = (string) Str::uuid7();
            $file = $this->folder().'/'.$id.'.ieb';
            $temporary = $file.'.part';
            try {
                $this->staged(function (string $directory) use ($id, $temporary, $kind): void {
                    $schema = $this->snapshot->capture($directory);
                    $this->archive->pack($directory, $temporary, [
                        'id' => $id, 'created_at' => now('UTC')->toAtomString(), 'kind' => $kind,
                        'ie_version' => config('backup.version'), 'schema' => $schema,
                    ]);
                });
                $this->staged(fn (string $directory): array => $this->extract($id, $temporary, $directory));
                if (! rename($temporary, $file)) {
                    throw new RuntimeException('No se pudo publicar la copia.');
                }
                $parent = fopen(dirname($file), 'rb');
                try {
                    if (! fsync($parent)) {
                        throw new RuntimeException('No se pudo sincronizar la carpeta de copias.');
                    }
                } finally {
                    fclose($parent);
                }
            } finally {
                File::delete($temporary);
            }
            $this->audit('create', $id);

            return $id;
        });
    }

    private function extract(string $id, string $file, string $directory): array
    {
        $manifest = $this->archive->unpack($file, $directory);
        foreach (['private', 'public'] as $disk) {
            File::ensureDirectoryExists($directory.'/'.$disk, 0700);
        }
        if ($manifest['id'] !== $id || $manifest['ie_version'] !== config('backup.version')
            || ! is_file($directory.'/institution/school.json')
            || $manifest['schema'] !== $this->snapshot->validate($directory.'/database.sqlite', $directory.'/private')) {
            throw new RuntimeException('La copia no corresponde al identificador, versión o esquema de IE.');
        }
        $this->snapshot->institution($directory.'/institution');

        return $manifest;
    }

    public function verify(string $id): array
    {
        return $this->lock->run(fn (): array => $this->staged(fn (string $directory): array => $this->extract($id, $this->path($id), $directory)));
    }

    public function download(string $id): string
    {
        return $this->lock->run(function () use ($id): string {
            $this->verify($id);
            $this->audit('download', $id);

            return $this->path($id);
        });
    }

    public function prepare(string $id): array
    {
        return $this->lock->run(function () use ($id): array {
            $this->installer->destinations($this->snapshot->targets());
            $manifest = $this->verify($id);
            $safety = $this->create('safety');
            if ($this->verify($safety)['schema'] !== $manifest['schema']) {
                throw new RuntimeException('El esquema instalado no coincide con la copia.');
            }
            $token = Str::random(64);
            $ticket = ['hash' => hash('sha256', $token), 'actor' => auth()->id(), 'expires' => time() + 900,
                'id' => $id, 'digest' => hash_file('sha256', $this->path($id)), 'safety' => $safety];
            File::replace(config('backup.state').'/confirmation.json', json_encode($ticket, JSON_THROW_ON_ERROR), 0600);

            return compact('manifest', 'safety', 'id', 'token');
        });
    }

    public function restore(string $id, string $token): void
    {
        $this->lock->run(function () use ($id, $token): void {
            $ticket = config('backup.state').'/confirmation.json';
            $data = is_file($ticket) ? json_decode(file_get_contents($ticket), true, flags: JSON_THROW_ON_ERROR) : null;
            if (! $data || $data['expires'] < time() || $data['id'] !== $id || $data['actor'] !== auth()->id()
                || ! hash_equals($data['hash'], hash('sha256', $token))
                || ! hash_equals($data['digest'], hash_file('sha256', $this->path($id)))) {
                throw new RuntimeException('Repita la validación antes de confirmar.');
            }
            unlink($ticket);
            $this->log('restore.start', $id);
            try {
                $this->staged(function (string $directory) use ($id): void {
                    $manifest = $this->extract($id, $this->path($id), $directory);
                    // Puede haber escrituras entre la vista previa y la confirmación.
                    $safety = $this->create('safety');
                    if ($this->verify($safety)['schema'] !== $manifest['schema']) {
                        throw new RuntimeException('El esquema instalado no coincide con la copia.');
                    }
                    $targets = $this->snapshot->targets();
                    $this->installer->install($directory, $targets, config('backup.state'), function () use ($manifest, $targets, $id): void {
                        if ($manifest['schema'] !== $this->snapshot->validate($targets['database.sqlite'], $targets['private'])) {
                            throw new RuntimeException('Falló la validación de la base restaurada.');
                        }
                        foreach ($manifest['files'] as $entry) {
                            if ($entry['path'] !== 'database.sqlite') {
                                [$disk, $path] = explode('/', $entry['path'], 2);
                                if (! hash_equals($entry['sha256'], hash_file('sha256', $targets[$disk].'/'.$path))) {
                                    throw new RuntimeException('Falló la validación de un archivo restaurado.');
                                }
                            }
                        }
                        $this->audit('restore', $id);
                    });
                });
                $this->log('restore.complete', $id);
            } catch (Throwable $exception) {
                $this->log('restore.error', $id);
                throw $exception;
            }
        });
    }

    public function recover(): void
    {
        $this->lock->run(function (): void {
            $this->installer->recover(config('backup.state'), $this->snapshot->targets());
            $this->log('restore.recover', null);
        }, true);
    }

    public function prune(): int
    {
        return $this->lock->run(function (): int {
            $keep = max(1, (int) $this->settings()['keep']);
            $count = 0;
            foreach ($this->listing() as $row) {
                try {
                    $this->verify($row['id']);
                } catch (RuntimeException) {
                    continue;
                }
                if (--$keep < 0) {
                    $this->remove($row['id']);
                    $count++;
                }
            }

            return $count;
        });
    }

    public function delete(string $id): void
    {
        $this->lock->run(function () use ($id): void {
            foreach ($this->listing() as $row) {
                if ($id !== $row['id']) {
                    try {
                        $this->verify($row['id']);
                    } catch (RuntimeException) {
                        continue;
                    }
                    $this->remove($id);

                    return;
                }
            }
            throw new RuntimeException('Debe conservar al menos una copia válida.');
        });
    }

    private function remove(string $id): void
    {
        if (! unlink($this->path($id))) {
            throw new RuntimeException('No se pudo eliminar la copia.');
        }
        $this->audit('delete', $id);
    }

    private function audit(string $action, string $id): void
    {
        $this->log($action, $id);
        AuditOperation::backup(auth()->user(), $id, $action);
    }

    private function log(string $action, ?string $id): void
    {
        $event = ['at' => now('UTC')->toAtomString(), 'action' => $action, 'id' => $id, 'actor' => auth()->id()];
        $line = json_encode($event, JSON_THROW_ON_ERROR)."\n";
        if (file_put_contents(config('backup.state').'/operations.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('No se pudo guardar el registro operativo.');
        }
    }
}
