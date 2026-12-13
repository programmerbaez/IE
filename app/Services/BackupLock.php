<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;

class BackupLock
{
    private mixed $handle = null;

    private bool $exclusive = false;

    private int $depth = 0;

    public function acquire(bool $exclusive = false, bool $recover = false): void
    {
        if ($this->handle) {
            if ($exclusive && ! $this->exclusive) {
                throw new RuntimeException('Se requiere acceso exclusivo.');
            }
            $this->depth++;

            return;
        }
        $state = config('backup.state');
        if (is_link($state) || is_link($state.'/installation.lock')) {
            throw new RuntimeException('El directorio de control no admite enlaces.');
        }
        File::ensureDirectoryExists($state, 0700);
        $handle = fopen($state.'/installation.lock', 'c');
        if (! $handle || ! flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            throw new RuntimeException('La instalación está ocupada. Intente de nuevo.');
        }
        if (! $recover && file_exists($state.'/restore.json')) {
            fclose($handle);
            throw new RuntimeException('Restauración interrumpida. Ejecute ie:backup:recover.');
        }
        $this->handle = $handle;
        $this->exclusive = $exclusive;
        $this->depth = 1;
    }

    public function release(): void
    {
        if ($this->handle && --$this->depth === 0) {
            fclose($this->handle);
            $this->handle = null;
            $this->exclusive = false;
        }
    }

    public function run(Closure $operation, bool $recover = false): mixed
    {
        if ($this->exclusive) {
            return $operation();
        }
        if ($this->handle) {
            throw new RuntimeException('Se requiere acceso exclusivo.');
        }
        $this->acquire(true, $recover);
        try {
            return $operation();
        } finally {
            $this->release();
        }
    }
}
