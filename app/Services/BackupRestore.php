<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

class BackupRestore
{
    private const DATABASE = 'database.sqlite';

    private const SIDECARS = ['-wal', '-shm', '-journal'];

    /**
     * @param  array{'database.sqlite': string, private: string, public: string, institution: string}  $targets
     */
    public function install(string $staging, array $targets, string $state, Closure $verify): void
    {
        $marker = $state.'/restore.json';
        $this->checkPath($state);
        $this->checkPath($staging);
        $this->ensure(! $this->exists($marker));
        $targets = $this->destinations($targets);
        $database = $targets[self::DATABASE];
        $this->checkSidecars($database);
        $this->checkSidecars($staging.'/'.self::DATABASE, true);
        $this->ensure(is_file($database) && DB::connection()->transactionLevel() === 0);
        $this->ensure(realpath(DB::connection()->getDatabaseName()) === realpath($database));

        $id = bin2hex(random_bytes(16));
        $original = array_map($this->exists(...), $targets);
        $journal = compact('id', 'targets', 'original');
        $this->writeJournal($marker, $journal, 'preparing');

        try {
            foreach ($targets as $name => $path) {
                $next = $path.'.new-'.$id;
                if ($original[$name] && $name !== self::DATABASE) {
                    $this->checkDirectory($path);
                }
                if ($name === 'sessions') {
                    $this->ensure(mkdir($next, 0700));
                } else {
                    $source = $staging.'/'.$name;
                    $this->ensure(is_dir($source) === ($name !== self::DATABASE));
                    $this->copy($source, $next);
                    if ($name === self::DATABASE) {
                        $this->sanitize($next);
                    }
                }
                $this->sync(dirname($path));
            }

            $this->checkSidecars($database);
            $this->checkpoint(DB::connection()->getPdo());
            DB::purge();
            $this->checkSidecars($database, true);
            $this->sync($database);
            $this->writeJournal($marker, $journal, 'swapping');

            foreach ($targets as $name => $path) {
                $old = $path.'.old-'.$id;
                if ($name === self::DATABASE) {
                    foreach (self::SIDECARS as $suffix) {
                        if ($this->exists($path.$suffix)) {
                            $this->move($path.$suffix, $old.$suffix);
                        }
                    }
                }
                if ($original[$name]) {
                    $this->move($path, $old);
                }
                $this->move($path.'.new-'.$id, $path);
            }

            $verify();
            $this->writeJournal($marker, $journal, 'committed');
        } catch (Throwable $error) {
            $this->recover($state, $targets);

            throw $error;
        }

        $this->recover($state, $targets);
    }

    /** @param  array<string, string>  $targets */
    public function recover(string $state, array $targets): void
    {
        $marker = $state.'/restore.json';
        $this->checkPath($state);
        if (! $this->exists($marker)) {
            return;
        }

        $this->ensure(is_file($marker));
        $journal = json_decode(file_get_contents($marker), true, flags: JSON_THROW_ON_ERROR);
        $targets = $this->destinations($targets);
        $this->ensure(($journal['targets'] ?? null) === $targets);
        $this->ensure(preg_match('/^[a-f0-9]{32}$/D', $journal['id'] ?? '') === 1);
        $this->ensure(in_array($journal['phase'] ?? null, ['preparing', 'swapping', 'committed'], true));
        $id = $journal['id'];

        if ($journal['phase'] === 'swapping') {
            DB::purge();
            foreach (array_reverse($targets) as $name => $path) {
                $old = $path.'.old-'.$id;
                $this->ensure(is_bool($journal['original'][$name] ?? null));
                if ($this->exists($old)) {
                    if ($name === self::DATABASE) {
                        foreach (self::SIDECARS as $suffix) {
                            $this->remove($path.$suffix);
                        }
                    }
                    $this->remove($path);
                    $this->move($old, $path);
                } elseif (! $journal['original'][$name] && ! $this->exists($path.'.new-'.$id)) {
                    $this->remove($path);
                    $this->sync(dirname($path));
                } elseif ($journal['original'][$name]) {
                    $this->ensure($this->exists($path));
                }

                if ($name === self::DATABASE) {
                    foreach (self::SIDECARS as $suffix) {
                        if ($this->exists($old.$suffix)) {
                            $this->move($old.$suffix, $path.$suffix);
                        }
                    }
                }
            }
            DB::connection()->getPdo();
        }

        foreach ($targets as $name => $path) {
            foreach (['.new-', '.old-'] as $prefix) {
                $temporary = $path.$prefix.$id;
                if ($name === self::DATABASE) {
                    foreach (self::SIDECARS as $suffix) {
                        $this->remove($temporary.$suffix);
                    }
                }
                $this->remove($temporary);
            }
            $this->sync(dirname($path));
        }
        $this->ensure(unlink($marker));
        $this->sync($state);
    }

    /**
     * @param  array<string, string>  $targets
     * @return array<string, string>
     */
    public function destinations(array $targets): array
    {
        if (config('session.driver') === 'file') {
            $targets['sessions'] = config('session.files');
        } elseif (config('session.driver') === 'database') {
            $this->ensure(in_array(config('session.connection'), [null, 'sqlite'], true) && config('session.table') === 'sessions');
        } else {
            $this->ensure(app()->runningUnitTests() && config('session.driver') === 'array');
        }
        BackupSnapshot::checkPaths($targets);
        foreach ($targets as $path) {
            $this->checkPath($path);
            $this->ensure(is_dir(dirname($path)));
        }

        return $targets;
    }

    private function sanitize(string $path): void
    {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->exec('PRAGMA synchronous = FULL');
        BackupSnapshot::clearTransientData($pdo);
        $this->checkpoint($pdo);
        $this->ensure($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
        unset($pdo);
        $this->checkSidecars($path, true);
        $this->sync($path);
    }

    private function checkpoint(PDO $pdo): void
    {
        [$busy, $pages, $written] = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM);
        $this->ensure($busy === 0 && $pages === $written && in_array($pages, [0, -1], true));
    }

    private function checkSidecars(string $path, bool $checkpointed = false): void
    {
        foreach (self::SIDECARS as $suffix) {
            $file = $path.$suffix;
            if ($this->exists($file)) {
                $this->ensure(is_file($file));
                if ($suffix === '-journal' || ($checkpointed && $suffix === '-wal')) {
                    $this->ensure(filesize($file) === 0);
                }
            }
        }
    }

    /** @param  array{id: string, targets: array<string, string>, original: array<string, bool>}  $journal */
    private function writeJournal(string $marker, array $journal, string $phase): void
    {
        $data = json_encode(['phase' => $phase] + $journal, JSON_THROW_ON_ERROR);
        $temporary = $marker.'.'.bin2hex(random_bytes(16));
        $file = fopen($temporary, 'xb');
        try {
            $this->ensure(fwrite($file, $data) === strlen($data) && fsync($file));
        } finally {
            fclose($file);
        }
        $this->move($temporary, $marker);
    }

    private function move(string $source, string $destination): void
    {
        $this->ensure(rename($source, $destination));
        $this->sync(dirname($destination));
    }

    private function sync(string $path): void
    {
        $file = fopen($path, 'rb');
        try {
            $this->ensure(fsync($file));
        } finally {
            fclose($file);
        }
    }

    private function copy(string $source, string $destination): void
    {
        $this->ensure($this->exists($source) && ! $this->exists($destination));
        if (is_dir($source)) {
            $this->ensure(mkdir($destination, 0700));
            foreach ($this->children($source) as $entry) {
                $this->copy($source.'/'.$entry, $destination.'/'.$entry);
            }
        } else {
            $this->ensure(is_file($source));
            $hash = hash_file('sha256', $source);
            $this->ensure($hash !== false && copy($source, $destination));
            $this->ensure(hash_file('sha256', $destination) === $hash && filesize($source) === filesize($destination));
        }
        $this->sync($destination);
    }

    private function remove(string $path): void
    {
        if (! $this->exists($path)) {
            return;
        }
        if (is_dir($path)) {
            foreach ($this->children($path) as $entry) {
                $this->remove($path.'/'.$entry);
            }
            $this->ensure(rmdir($path));
        } else {
            $this->ensure(unlink($path));
        }
    }

    /** @return array<int, string> */
    private function children(string $path): array
    {
        return array_diff(scandir($path), ['.', '..']);
    }

    private function checkPath(string $path): void
    {
        $this->ensure(str_starts_with($path, '/') && $path !== '/');
        while ($path !== '/') {
            $this->ensure(! is_link($path) && ! in_array(basename($path), ['.', '..'], true));
            $path = dirname($path);
        }
    }

    private function checkDirectory(string $path): void
    {
        $this->ensure(is_dir($path));
        foreach ($this->children($path) as $entry) {
            $child = $path.'/'.$entry;
            $this->ensure($this->exists($child));
            if (is_dir($child)) {
                $this->checkDirectory($child);
            } else {
                $this->ensure(is_file($child));
            }
        }
    }

    private function exists(string $path): bool
    {
        clearstatcache(true, $path);
        $this->ensure(! is_link($path));

        return file_exists($path);
    }

    private function ensure(bool $success): void
    {
        if (! $success) {
            throw new RuntimeException('No se pudo completar la restauración de forma segura.');
        }
    }
}
