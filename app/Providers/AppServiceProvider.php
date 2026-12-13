<?php

namespace App\Providers;

use App\Services\BackupLock;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(BackupLock::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! $this->app->runningInConsole() || $this->app->runningUnitTests()) {
            return;
        }

        $guarded = static fn (?string $name): bool => ! preg_match('/^(ie:backup(?:$|:)|schedule:(?:work|run)$|serve$)/', (string) $name);
        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($guarded): void {
            if ($guarded($event->command)) {
                app(BackupLock::class)->acquire();
            }
        });
        Event::listen(CommandFinished::class, function (CommandFinished $event) use ($guarded): void {
            if ($guarded($event->command)) {
                app(BackupLock::class)->release();
            }
        });
    }
}
