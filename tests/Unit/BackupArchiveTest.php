<?php

namespace Tests\Unit;

use App\Services\BackupArchive;
use Illuminate\Container\Container;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BackupArchiveTest extends TestCase
{
    private const METADATA = [
        'id' => 'respaldo-123',
        'created_at' => '2026-01-01T00:00:00Z',
        'ie_version' => '1.0',
        'schema' => 1,
        'kind' => 'manual',
    ];

    private Container $previous;

    private string $root;

    private string $source;

    private string $archive;

    private string $stage;

    private BackupArchive $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Container::getInstance();
        Container::setInstance(new Container);
        app()->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $this->root = realpath(sys_get_temp_dir()).'/ie-'.bin2hex(random_bytes(12));
        $this->source = $this->root.'/snapshot';
        $this->archive = $this->root.'/backup.ie';
        $this->stage = $this->root.'/stage';
        mkdir($this->source, 0700, true);
        mkdir($this->stage, 0700);
        $this->service = new BackupArchive;
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_encrypted_round_trip_preserves_inventory_and_binary_files(): void
    {
        $files = [
            'database.sqlite' => str_repeat("contenido privado\0", 10000),
            'private/a/nota.txt' => 'abc',
            'public/vacío' => '',
            'institution/logo.png' => "\xff\x01",
        ];
        foreach ($files as $path => $content) {
            $target = $this->source.'/'.$path;
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            file_put_contents($target, $content);
        }
        $this->service->pack($this->source, $this->archive, self::METADATA + ['key' => 'omitida']);
        $ciphertext = file_get_contents($this->archive);
        $this->assertStringNotContainsString('contenido privado', $ciphertext);
        $this->assertStringNotContainsString('respaldo-123', $ciphertext);

        $manifest = $this->service->unpack($this->archive, $this->stage);

        $inventory = array_column($manifest['files'], null, 'path');
        unset($manifest['files']);
        $this->assertSame(['format' => 1] + self::METADATA, $manifest);
        $this->assertCount(4, $inventory);
        foreach ($files as $path => $content) {
            $this->assertSame($content, file_get_contents($this->stage.'/'.$path));
            $this->assertSame(['path' => $path, 'size' => strlen($content), 'sha256' => hash('sha256', $content)], $inventory[$path]);
        }
    }

    public static function corruptions(): array
    {
        return [['tamper'], ['truncate'], ['append'], ['wrong-key']];
    }

    #[DataProvider('corruptions')]
    public function test_rejects_unauthenticated_or_incomplete_archives(string $change): void
    {
        file_put_contents($this->source.'/database.sqlite', 'abc');
        $this->service->pack($this->source, $this->archive, self::METADATA);
        $data = file_get_contents($this->archive);
        match ($change) {
            'tamper' => $data[50] = $data[50] ^ "\x01",
            'truncate' => $data = substr($data, 0, -17),
            'append' => $data .= 'x',
            'wrong-key' => app()->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC')),
        };
        file_put_contents($this->archive, $data);

        $this->expectException(RuntimeException::class);
        $this->service->unpack($this->archive, $this->stage);
    }

    public static function invalidFiles(): array
    {
        return [
            'traversal' => ['private/../../escape'],
            'absolute' => ['/public/file'],
            'backslash' => ['public/..\\file'],
            'unexpected root' => ['config/app.php'],
            'duplicate' => ['database.sqlite'],
            'wrong digest' => ['institution/logo', 0, true],
            'total over 4 GiB' => ['private/file', 4294967296],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function test_rejects_invalid_authenticated_inventory(string $path, int $size = 0, bool $badHash = false): void
    {
        $json = json_encode(self::METADATA + ['format' => 1, 'files' => [
            ['path' => 'database.sqlite', 'size' => 1, 'sha256' => hash('sha256', 'x')],
            ['path' => $path, 'size' => $size, 'sha256' => hash('sha256', $badHash ? 'invalid' : '')],
        ]], JSON_THROW_ON_ERROR);
        $key = hash_hkdf('sha256', app('encrypter')->getKey(), 32, 'ie-backup-v1');
        [$state, $data] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        foreach ([pack('N', strlen($json)), $json, 'x'] as $message) {
            $data .= sodium_crypto_secretstream_xchacha20poly1305_push($state, $message);
        }
        $data .= sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        file_put_contents($this->archive, $data);

        $this->expectException(RuntimeException::class);
        try {
            $this->service->unpack($this->archive, $this->stage);
        } finally {
            if (! $badHash) {
                $this->assertFileDoesNotExist($this->stage.'/database.sqlite');
            }
        }
    }

    public function test_rejects_symlinks_in_snapshot(): void
    {
        file_put_contents($this->source.'/database.sqlite', 'abc');
        symlink($this->stage, $this->source.'/public');

        $this->expectException(RuntimeException::class);
        $this->service->pack($this->source, $this->archive, self::METADATA);
    }

    public function test_rejects_destination_inside_snapshot(): void
    {
        file_put_contents($this->source.'/database.sqlite', 'abc');

        $this->expectException(RuntimeException::class);
        $this->service->pack($this->source, $this->source.'/backup.ie', self::METADATA);
    }

    public function test_rejects_staging_under_a_symlink(): void
    {
        file_put_contents($this->source.'/database.sqlite', 'abc');
        $this->service->pack($this->source, $this->archive, self::METADATA);
        mkdir($this->stage.'/empty', 0700);
        symlink($this->stage, $this->root.'/link');

        $this->expectException(RuntimeException::class);
        $this->service->unpack($this->archive, $this->root.'/link/empty');
    }

    public function test_does_not_overwrite_existing_staging_files(): void
    {
        file_put_contents($this->source.'/database.sqlite', 'abc');
        $this->service->pack($this->source, $this->archive, self::METADATA);
        file_put_contents($this->stage.'/.hidden', 'keep');

        $this->expectException(RuntimeException::class);
        $this->service->unpack($this->archive, $this->stage);
    }
}
