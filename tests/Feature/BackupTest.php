<?php

namespace Tests\Feature;

use App\Models\Score;
use App\Models\User;
use App\Services\BackupLock;
use App\Services\BackupRestore;
use App\Services\BackupService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BackupTest extends TestCase
{
    private string $directory;

    private BackupService $backups;

    /** @var array{database.sqlite: string, private: string, public: string, institution: string} */
    private array $targets;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = realpath(sys_get_temp_dir()).'/ie-backup-'.Str::uuid();
        mkdir($this->directory, 0700);
        $this->app->useStoragePath($this->directory);
        $this->targets = [
            'database.sqlite' => $this->directory.'/database.sqlite',
            'private' => $this->directory.'/private',
            'public' => $this->directory.'/public',
            'institution' => $this->directory.'/state/institution',
        ];
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $this->targets['database.sqlite'],
            'database.connections.sqlite.journal_mode' => 'WAL',
            'backup.state' => $this->directory.'/state',
            'backup.root' => $this->directory.'/backups',
            'filesystems.disks.local.root' => $this->targets['private'],
            'filesystems.disks.public.root' => $this->targets['public'],
            'school.logo' => null,
            'session.files' => $this->directory.'/sessions',
            'view.compiled' => $this->directory.'/views',
        ]);
        DB::purge('sqlite');
        Storage::forgetDisk(['local', 'public']);
        touch($this->targets['database.sqlite']);
        foreach (['private', 'public', 'state/institution', 'backups', 'sessions', 'views'] as $path) {
            File::ensureDirectoryExists($this->directory.'/'.$path);
        }
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
        $this->backups = app(BackupService::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            DB::purge('sqlite');
            File::deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_restore_recovers_wal_scores_audit_users_and_files_without_reviving_sessions(): void
    {
        DB::statement('PRAGMA wal_autocheckpoint = 0');
        $score = Score::factory()->create(['numeric_score' => 4.5]);
        $audit = DB::table('audit_entries')->where('entity', 'scores')->where('entity_id', $score->id)->sole();
        $user = User::factory()->create(['name' => 'Original']);
        DB::table('sessions')->insert(['id' => 'old', 'user_id' => $user->id, 'payload' => 'test', 'last_activity' => time()]);
        Storage::disk('local')->put('justifications/proof.pdf', "PDF\0original");
        Storage::disk('public')->put('photo.jpg', 'original');
        $this->assertFileExists($this->targets['database.sqlite'].'-wal');

        $id = $this->backups->create();
        $manifest = $this->backups->verify($id);
        $this->assertSame($id, $manifest['id']);
        $this->assertSame('1.0.0', $manifest['ie_version']);
        $this->assertArrayHasKey('schema', $manifest);
        $this->assertNotEmpty($manifest['files']);

        $score->update(['numeric_score' => 2.1]);
        $user->update(['name' => 'Posterior']);
        Storage::disk('local')->delete('justifications/proof.pdf');
        Storage::disk('public')->put('photo.jpg', 'changed');
        Storage::disk('local')->put('later.txt', 'later');
        $prepared = $this->backups->prepare($id);
        $this->assertSame($id, $prepared['id']);
        $this->assertSame($manifest, $prepared['manifest']);
        $this->assertNotSame($id, $prepared['safety']);
        $this->assertSame($prepared['safety'], $this->backups->verify($prepared['safety'])['id']);

        $this->backups->restore($id, $prepared['token']);

        $this->assertDatabaseHas('scores', ['id' => $score->id, 'numeric_score' => 4.5]);
        $this->assertDatabaseHas('audit_entries', (array) $audit);
        $this->assertDatabaseMissing('audit_entries', ['entity' => 'scores', 'entity_id' => $score->id, 'action' => 'update']);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Original', 'remember_token' => null]);
        $this->assertDatabaseCount('sessions', 0);
        $this->assertSame("PDF\0original", Storage::disk('local')->get('justifications/proof.pdf'));
        $this->assertSame('original', Storage::disk('public')->get('photo.jpg'));
        Storage::disk('local')->assertMissing('later.txt');
    }

    public function test_corruption_after_preparation_blocks_restore_without_changing_live_data(): void
    {
        $id = $this->backups->create();
        $user = User::factory()->create();
        $prepared = $this->backups->prepare($id);
        File::put(config('backup.root').'/local/'.$id.'.ieb', 'corrupt');

        $this->assertThrows(fn () => $this->backups->verify($id), RuntimeException::class);
        $this->assertThrows(fn () => $this->backups->restore($id, $prepared['token']), RuntimeException::class);
        $this->assertModelExists($user);
    }

    public function test_unsafe_storage_and_session_configurations_block_restoration(): void
    {
        $id = $this->backups->create();
        config(['session.driver' => 'cookie']);
        $this->assertThrows(fn () => $this->backups->prepare($id), RuntimeException::class);
        config(['session.driver' => 'database', 'session.connection' => 'external']);
        $this->assertThrows(fn () => $this->backups->prepare($id), RuntimeException::class);
        config(['session.connection' => null, 'filesystems.disks.local.root' => $this->targets['public'].'/nested']);
        $this->assertThrows(fn () => $this->backups->prepare($id), RuntimeException::class);
        $this->assertCount(1, $this->backups->listing());
        $this->assertFileDoesNotExist(config('backup.state').'/restore.json');
    }

    public function test_concurrent_readers_block_backups_and_exclusive_access_blocks_the_web(): void
    {
        $other = new BackupLock;
        $other->acquire();
        $other->acquire();
        $other->release();
        $this->assertThrows(fn () => $this->backups->create(), RuntimeException::class);
        $other->release();
        $other->acquire(true);
        $this->get('/')->assertServiceUnavailable();
        $other->release();
        $this->get('/')->assertOk();
    }

    public function test_incompatible_version_blocks_preparation(): void
    {
        $id = $this->backups->create();
        config(['backup.version' => '99.0.0']);

        $this->expectException(RuntimeException::class);
        $this->backups->prepare($id);
    }

    public function test_retention_preserves_the_last_valid_backup_when_the_newest_is_corrupt(): void
    {
        $settings = $this->backups->settings();
        $this->assertSame('local', $settings['folder']);
        $this->assertSame(10, $settings['keep']);
        $this->assertFalse($settings['enabled']);
        $this->assertSame('02:00', $settings['time']);
        $old = $this->backups->create();
        touch(config('backup.root').'/local/'.$old.'.ieb', time() - 120);
        $valid = $this->backups->create();
        touch(config('backup.root').'/local/'.$valid.'.ieb', time() - 60);
        $broken = $this->backups->create();
        File::put(config('backup.root').'/local/'.$broken.'.ieb', 'corrupt');
        $this->backups->configure(['keep' => 1] + $settings);

        $this->assertSame(1, $this->backups->prune());

        $this->assertFileDoesNotExist(config('backup.root').'/local/'.$old.'.ieb');
        $this->assertThrows(fn () => $this->backups->delete($valid), RuntimeException::class);
        $this->assertSame($valid, $this->backups->verify($valid)['id']);
    }

    public function test_guests_and_teachers_cannot_manage_backups(): void
    {
        $this->get(route('backups.index'))->assertRedirect(route('login'));
        $id = $this->backups->create();
        $this->actingAs(User::factory()->create());

        $this->get(route('backups.index'))->assertForbidden();
        $this->post(route('backups.create'))->assertForbidden();
        $this->post(route('backups.download', $id))->assertForbidden();
        $this->put(route('backups.settings'), $this->backups->settings())->assertForbidden();
        $this->post(route('backups.prepare', $id))->assertForbidden();
        $this->post(route('backups.restore', $id))->assertForbidden();
        $this->assertCount(1, $this->backups->listing());
    }

    public function test_restore_invalidates_the_database_session_used_to_create_the_backup(): void
    {
        config(['session.driver' => 'database', 'session.connection' => 'sqlite']);
        $admin = User::factory()->create(['role' => 'admin']);
        $login = $this->post(route('login'), ['email' => $admin->email, 'password' => 'password']);
        $login->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
        $cookie = config('session.cookie');
        $session = $login->getCookie($cookie)->getValue();
        $this->assertDatabaseHas('sessions', ['id' => $session, 'user_id' => $admin->id]);
        $this->withCookie($cookie, $session);
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->post(route('backups.create'))->assertRedirect(route('backups.index'));
        $id = $this->backups->listing()[0]['id'];
        $preview = $this->backups->prepare($id);

        $this->post(route('backups.restore', $id), ['token' => $preview['token'], 'confirmation' => 'RESTAURAR'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('sessions', ['id' => $session]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $admin->id]);
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->withCookie($cookie, $session)->get(route('backups.index'))->assertRedirect(route('login'));
    }

    public function test_admin_download_records_the_backup_and_actor_in_both_audit_logs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $id = $this->backups->create();

        $this->actingAs($admin)->post(route('backups.download', $id))->assertOk()->assertDownload($id.'.ieb');

        $this->assertDatabaseHas('audit_entries', [
            'entity' => 'backups', 'action' => 'download', 'actor_id' => $admin->id, 'reason' => 'Copia '.$id,
        ]);
        $event = File::lines(config('backup.state').'/operations.jsonl')->filter()
            ->map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR))
            ->sole('action', 'download');
        $this->assertSame($id, $event['id']);
        $this->assertSame($admin->id, $event['actor']);
    }

    public function test_unfinished_restore_blocks_web_requests(): void
    {
        File::put(config('backup.state').'/restore.json', '{"phase":"swapping"}');

        $this->get('/')->assertServiceUnavailable();
        $this->get(route('backups.index'))->assertServiceUnavailable();
    }

    public function test_web_settings_control_the_scheduler_filter_and_reject_unsafe_folders(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $event = collect(Schedule::events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'ie:backup --scheduled'));
        $this->travelTo(now()->setTime(2, 0));
        $this->assertFalse($event->filtersPass($this->app));
        $settings = ['folder' => 'diarias', 'time' => '03:15', 'keep' => 5, 'enabled' => true];

        $this->put(route('backups.settings'), $settings)->assertRedirect(route('backups.index'))->assertSessionHasNoErrors();
        $this->assertFalse($event->filtersPass($this->app));
        $this->travelTo(now()->setTime(3, 15));
        $this->assertTrue($event->isDue($this->app));
        $this->assertTrue($event->filtersPass($this->app));
        $this->travel(1)->minute();
        $this->assertFalse($event->filtersPass($this->app));

        $this->put(route('backups.settings'), ['folder' => '../externa'] + $settings)->assertSessionHasErrors('folder');
        $this->put(route('backups.settings'), ['time' => '25:00'] + $settings)->assertSessionHasErrors('time');
        foreach ($settings as $key => $value) {
            $this->assertSame($value, $this->backups->settings()[$key]);
        }
        $this->assertDirectoryDoesNotExist($this->directory.'/externa');
    }

    public function test_home_uses_the_restored_institution_and_emblem(): void
    {
        config(['school.institution' => 'Colegio del Norte', 'school.logo' => 'logo.svg', 'school.restored' => true]);
        $logo = '<svg xmlns="http://www.w3.org/2000/svg"><title>Escudo</title></svg>';
        File::put($this->targets['institution'].'/logo.svg', $logo);
        $id = $this->backups->create();
        config(['school.institution' => 'Colegio del Sur', 'school.logo' => null, 'school.restored' => false]);
        File::delete($this->targets['institution'].'/logo.svg');
        $preview = $this->backups->prepare($id);

        $this->backups->restore($id, $preview['token']);

        $this->get('/')->assertOk()->assertSee('Colegio del Norte')->assertDontSee('Colegio del Sur')->assertSee(route('school.logo'));
        $this->assertSame('Colegio del Norte', config('school.institution'));
        $response = $this->get(route('school.logo'))->assertOk();
        $this->assertSame($logo, File::get($response->baseResponse->getFile()->getPathname()));
    }

    public function test_admin_must_confirm_restore_explicitly(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('backups.index'))->assertOk();
        $this->post(route('backups.create'))->assertRedirect();
        $id = $this->backups->listing()[0]['id'];
        $later = User::factory()->create();
        $form = $this->followingRedirects()->post(route('backups.prepare', $id))->assertOk()->assertSee('RESTAURAR');
        $this->assertSame(1, preg_match('/name="token"[^>]*value="([^"]+)"/', $form->getContent(), $matches));
        $token = $matches[1];

        $this->post(route('backups.restore', $id), ['token' => $token, 'confirmation' => 'NO'])
            ->assertSessionHasErrors('confirmation');
        $this->assertModelExists($later);
        $this->followingRedirects()->post(route('backups.restore', $id), ['token' => $token, 'confirmation' => 'RESTAURAR'])
            ->assertSuccessful();
        $this->assertModelMissing($later);
    }

    public function test_cli_requires_confirmation_before_replacing_data(): void
    {
        $this->artisan('ie:backup')->assertSuccessful();
        $id = $this->backups->listing()[0]['id'];
        $this->artisan('ie:backup:list')->expectsOutputToContain($id)->assertSuccessful();
        $this->artisan('ie:backup:verify', ['id' => $id])->assertSuccessful();
        $later = User::factory()->create();

        $this->artisan('ie:backup:restore', ['id' => $id, '--confirm' => 'NO'])->assertFailed();
        $this->assertModelExists($later);
        $this->artisan('ie:backup:restore', ['id' => $id, '--confirm' => 'RESTAURAR'])->assertSuccessful();
        $this->assertModelMissing($later);
        $this->artisan('ie:backup:prune')->assertSuccessful();
    }

    private function stageReplacement(): string
    {
        DB::purge('sqlite');
        $staging = $this->directory.'/staging';
        File::ensureDirectoryExists($staging);
        File::copy($this->targets['database.sqlite'], $staging.'/database.sqlite');
        User::factory()->create(['email' => 'original@ie.test']);
        DB::purge('sqlite');
        foreach (['private', 'public', 'institution'] as $key) {
            File::ensureDirectoryExists($staging.'/'.$key);
            File::put($staging.'/'.$key.'/marker', 'new');
            File::put($this->targets[$key].'/marker', 'original');
        }

        return $staging;
    }

    private function assertOriginalTargets(): void
    {
        $this->assertDatabaseHas('users', ['email' => 'original@ie.test']);
        foreach (['private', 'public', 'institution'] as $key) {
            $this->assertSame('original', File::get($this->targets[$key].'/marker'));
        }
        $this->assertFileDoesNotExist(config('backup.state').'/restore.json');
    }

    public function test_failed_post_install_verification_rolls_back_every_target(): void
    {
        $staging = $this->stageReplacement();
        $this->assertThrows(function () use ($staging): void {
            app(BackupRestore::class)->install($staging, $this->targets, config('backup.state'), function (): void {
                $this->assertSame('new', File::get($this->targets['private'].'/marker'));
                throw new RuntimeException('Verification failed');
            });
        }, RuntimeException::class, 'Verification failed');

        $this->assertOriginalTargets();
    }

    public function test_recovery_after_child_is_killed_during_verification(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Requires pcntl and posix.');
        }
        $staging = $this->stageReplacement();
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                app(BackupRestore::class)->install($staging, $this->targets, config('backup.state'), static function (): void {
                    posix_kill(getmypid(), SIGKILL);
                });
            } finally {
                exit(1);
            }
        }
        $this->assertGreaterThan(0, $pid);
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertTrue(pcntl_wifsignaled($status));
        $this->assertSame(SIGKILL, pcntl_wtermsig($status));
        $this->assertFileExists(config('backup.state').'/restore.json');
        $this->assertSame('new', File::get($this->targets['private'].'/marker'));

        $this->backups->recover();

        $this->assertOriginalTargets();
    }
}
