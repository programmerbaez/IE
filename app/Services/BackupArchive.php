<?php

namespace App\Services;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

class BackupArchive
{
    private const CHUNK = 65536;

    private const MAX_MANIFEST = 4194304;

    private const MAX_FILES = 10000;

    private const MAX_BYTES = 4294967296;

    private const METADATA = ['id', 'created_at', 'ie_version', 'schema', 'kind'];

    /**
     * @param  array{id:string,created_at:string,ie_version:string,schema:mixed,kind:string}  $metadata
     */
    public function pack(string $source, string $destination, array $metadata): void
    {
        $source = $this->directory($source);
        $parent = $this->directory(dirname($destination));
        $this->check(! str_starts_with($parent.DIRECTORY_SEPARATOR, $source.DIRECTORY_SEPARATOR) && ! is_link($destination) && ! file_exists($destination));

        $files = [];
        $total = 0;
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($entries as $entry) {
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($source) + 1));
            $this->check(! $entry->isLink());
            $this->validatePath($path, $entry->isDir());
            if ($entry->isDir()) {
                continue;
            }

            $this->check($entry->isFile() && stat($entry->getPathname())['nlink'] === 1);
            $size = $entry->getSize();
            $this->check(count($files) < self::MAX_FILES && $size >= 0 && $size <= self::MAX_BYTES - $total);
            $total += $size;
            $files[] = ['path' => $path, 'size' => $size, 'sha256' => hash_file('sha256', $entry->getPathname())];
        }

        $manifest = ['format' => 1, 'files' => $files] + array_intersect_key($metadata, array_flip(self::METADATA));
        $this->validateManifest($manifest);
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 15);
        $this->check(strlen($json) <= self::MAX_MANIFEST);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key());
        $output = fopen($destination, 'xb');
        $this->check($output !== false);
        try {
            $this->check(chmod($destination, 0600));
            $this->write($output, $header);
            $this->push($output, $state, pack('N', strlen($json)));
            $this->push($output, $state, $json);
            foreach ($files as $file) {
                $input = fopen($source.'/'.$file['path'], 'rb');
                $this->check($input !== false);
                try {
                    $hash = hash_init('sha256');
                    for ($left = $file['size']; $left > 0; $left -= self::CHUNK) {
                        $chunk = $this->read($input, min($left, self::CHUNK));
                        hash_update($hash, $chunk);
                        $this->push($output, $state, $chunk);
                    }
                    $this->check(fread($input, 1) === '' && feof($input) && hash_final($hash) === $file['sha256']);
                } finally {
                    fclose($input);
                }
            }
            $this->push($output, $state, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->check(fflush($output) && fsync($output));
        } catch (Throwable $exception) {
            fclose($output);
            unlink($destination);
            throw $exception;
        }
        fclose($output);
    }

    /**
     * @return array{format:int,id:string,created_at:string,ie_version:string,schema:mixed,kind:string,files:list<array{path:string,size:int,sha256:string}>}
     */
    public function unpack(string $archive, string $emptyDirectory): array
    {
        $root = $this->directory($emptyDirectory);
        $this->check((fileperms($root) & 0077) === 0 && ! (new FilesystemIterator($root))->valid());
        $this->directory(dirname($archive));
        $this->check(! is_link($archive) && is_file($archive) && realpath($archive) !== false);
        $input = fopen($archive, 'rb');
        $this->check($input !== false);
        try {
            $header = $this->read($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key());
            $length = unpack('N', $this->pull($input, $state, 4))[1];
            $this->check($length > 0 && $length <= self::MAX_MANIFEST);
            $manifest = json_decode($this->pull($input, $state, $length), true, 16, JSON_THROW_ON_ERROR);
            $this->check(is_array($manifest));
            $this->validateManifest($manifest);

            foreach ($manifest['files'] as $file) {
                $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file['path']);
                $parent = dirname($target);
                if (! is_dir($parent)) {
                    $this->check(mkdir($parent, 0700, true));
                }
                $this->check(realpath($parent) === $parent && ! is_link($target) && ! file_exists($target));
                $output = fopen($target, 'xb');
                $this->check($output !== false);
                try {
                    $hash = hash_init('sha256');
                    for ($left = $file['size']; $left > 0; $left -= self::CHUNK) {
                        $chunk = $this->pull($input, $state, min($left, self::CHUNK));
                        hash_update($hash, $chunk);
                        $this->write($output, $chunk);
                    }
                    $this->check(fflush($output) && hash_final($hash) === $file['sha256']);
                } finally {
                    fclose($output);
                }
            }
            $this->pull($input, $state, 0, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->check(fread($input, 1) === '' && feof($input));

            return $manifest;
        } finally {
            fclose($input);
        }
    }

    private function validateManifest(array $manifest): void
    {
        $this->check(($manifest['format'] ?? null) === 1 && count($manifest) === 7);
        foreach (self::METADATA as $key) {
            $value = $manifest[$key] ?? null;
            $this->check((is_string($value) && $value !== '') || ($key === 'schema' && is_int($value)));
        }
        $files = $manifest['files'] ?? null;
        $this->check(is_array($files) && array_is_list($files) && count($files) <= self::MAX_FILES);
        $seen = [];
        $total = 0;
        foreach ($files as $file) {
            $this->check(is_array($file) && count($file) === 3 && is_string($file['path'] ?? null));
            $this->validatePath($file['path'], false);
            $path = mb_strtolower($file['path']);
            $this->check(! isset($seen[$path]));
            $seen[$path] = true;
            $size = $file['size'] ?? null;
            $this->check(is_int($size) && $size >= 0 && $size <= self::MAX_BYTES - $total);
            $total += $size;
            $this->check(is_string($file['sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $file['sha256']));
        }
        $this->check(isset($seen['database.sqlite']));
    }

    private function validatePath(string $path, bool $directory): void
    {
        if (! $directory && $path === 'database.sqlite') {
            return;
        }
        $parts = explode('/', $path);
        $this->check(strlen($path) <= 512 && count($parts) <= 32 && ($directory || count($parts) > 1));
        $this->check(in_array(array_shift($parts), ['private', 'public', 'institution'], true));
        foreach ($parts as $part) {
            $this->check($part !== '' && strlen($part) <= 255 && ! preg_match('/[\\\\:*?"<>|\x00-\x1f\x7f]|[. ]\z|\A\.env(?:\.|\z)/i', $part));
        }
    }

    private function directory(string $path): string
    {
        $resolved = realpath($path);
        $this->check($resolved !== false && is_dir($resolved));
        for ($part = rtrim($path, '/\\'); $part !== dirname($part); $part = dirname($part)) {
            $this->check(! is_link($part));
        }

        return $resolved;
    }

    private function key(): string
    {
        return hash_hkdf('sha256', app('encrypter')->getKey(), 32, 'ie-backup-v1');
    }

    private function push(mixed $output, string &$state, string $message, int $tag = 0): void
    {
        $this->write($output, sodium_crypto_secretstream_xchacha20poly1305_push($state, $message, '', $tag));
    }

    private function pull(mixed $input, string &$state, int $length, int $tag = 0): string
    {
        $ciphertext = $this->read($input, $length + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
        $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $ciphertext);
        $this->check($result !== false && $result[1] === $tag);

        return $result[0];
    }

    private function read(mixed $input, int $length): string
    {
        $data = fread($input, $length);
        $this->check($data !== false && strlen($data) === $length);

        return $data;
    }

    private function write(mixed $output, string $data): void
    {
        $this->check(fwrite($output, $data) === strlen($data));
    }

    private function check(bool $valid): void
    {
        if (! $valid) {
            throw new RuntimeException('La copia de seguridad no es válida o no se pudo procesar de forma segura.');
        }
    }
}
