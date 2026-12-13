<?php

namespace App\Http\Controllers;

use App\Services\BackupService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupController extends Controller
{
    public function __construct(private BackupService $backups) {}

    public function index(?array $preview = null, ?array $verified = null): View
    {
        $backups = $this->backups->listing();
        $settings = $this->backups->settings();

        return view('ie.backups', compact('backups', 'settings', 'preview', 'verified'));
    }

    public function create(): RedirectResponse
    {
        $this->backups->create();

        return to_route('backups.index')->with('status', 'Copia creada y verificada.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->backups->configure($request->only('folder', 'time', 'keep') + ['enabled' => $request->boolean('enabled')]);

        return to_route('backups.index')->with('status', 'Configuración guardada.');
    }

    public function verify(string $id): View
    {
        return $this->index(verified: $this->backups->verify($id));
    }

    public function prepare(string $id): View
    {
        return $this->index(preview: $this->backups->prepare($id));
    }

    public function restore(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'in:RESTAURAR'], 'token' => ['required', 'string', 'size:64']]);
        $this->backups->restore($id, $data['token']);
        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->with('status', 'Restauración completada. Inicia sesión nuevamente.');
    }

    public function download(string $id): BinaryFileResponse
    {
        return response()->download($this->backups->download($id), $id.'.ieb', [
            'Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function delete(Request $request, string $id): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:ELIMINAR']]);
        $this->backups->delete($id);

        return to_route('backups.index')->with('status', 'Copia eliminada.');
    }

    public function logo(): BinaryFileResponse
    {
        $logo = config('school.logo');
        abort_unless(config('school.restored') && preg_match('/\Alogo\.(png|webp|svg|jpe?g)\z/', (string) $logo), 404);

        return response()->file(config('backup.state').'/institution/'.$logo, [
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
