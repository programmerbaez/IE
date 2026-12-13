<?php

namespace App\Http\Middleware;

use App\Services\BackupLock;
use App\Services\BackupSnapshot;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class ProtectInstallation
{
    public function __construct(private BackupLock $lock) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->lock->acquire($request->is('sistema/copias', 'sistema/copias/*') && ! $request->isMethodSafe());
        } catch (RuntimeException) {
            return response('Sistema ocupado o en mantenimiento. Intente más tarde.', 503, ['Retry-After' => '30']);
        }
        app(BackupSnapshot::class)->loadInstitution();

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->lock->release();
    }
}
