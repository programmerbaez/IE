<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordResetCode;
use App\Models\User;
use App\Services\PasswordRecovery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class PasswordRecoveryController extends Controller
{
    public function code(Request $request): View|RedirectResponse
    {
        $challenge = $request->session()->get('password_recovery_challenge');
        $entry = is_string($challenge) ? PasswordResetCode::query()->where('challenge_id', $challenge)
            ->whereNull('used_at')->whereNull('revoked_at')->first() : null;
        if (! $entry || $entry->expires_at->isPast()) {
            return redirect()->route('password.request');
        }
        $user = User::findOrFail($entry->user_id);
        $maskedEmail = preg_replace('/(^.).*(@.*$)/', '$1•••$2', $user->email);

        return view('auth.reset-password', [
            'email' => $user->email,
            'maskedEmail' => $maskedEmail,
            'expiresAt' => $entry->expires_at->toIso8601String(),
        ]);
    }

    public function verify(Request $request, PasswordRecovery $recovery): RedirectResponse
    {
        $submittedCode = $request->input('code');
        $data = $request->merge([
            'code' => is_array($submittedCode) ? implode('', $submittedCode) : $submittedCode,
        ])->validate(['code' => ['required', 'string', 'size:6', 'regex:/^[A-HJ-NP-Z2-9]{6}$/']]);
        $challenge = $request->session()->get('password_recovery_challenge');
        if (! is_string($challenge)) {
            return back()->withErrors(['code' => 'El código no es válido o ha vencido.']);
        }
        $entry = PasswordResetCode::query()->where('challenge_id', $challenge)->first();
        if (! $entry) {
            return back()->withErrors(['code' => 'El código no es válido o ha vencido.']);
        }
        if (! $recovery->verify($challenge, $data['code'])) {
            return back()->withErrors(['code' => 'El código no es válido o ha vencido.']);
        }
        $request->session()->put('password_recovery_grant', [
            'challenge' => $challenge,
            'user_id' => $entry->user_id,
            'expires_at' => $entry->expires_at->timestamp,
        ]);

        return redirect()->route('password.reset.form');
    }

    public function resend(Request $request, PasswordRecovery $recovery): RedirectResponse
    {
        $challenge = $request->session()->get('password_recovery_challenge');
        $entry = is_string($challenge) ? PasswordResetCode::query()->where('challenge_id', $challenge)->first() : null;
        if ($entry) {
            $user = User::query()->whereKey($entry->user_id)->where('is_active', true)->first();
            if ($user) {
                $newChallenge = $recovery->requestCode($user->email, (string) $request->ip());
                if ($newChallenge) {
                    $request->session()->put('password_recovery_challenge', $newChallenge);
                }
            }
        }

        return back()->with('status', 'Si el correo está habilitado para recuperación, recibirás un código.');
    }

    public function create(Request $request): View|RedirectResponse
    {
        $grant = $request->session()->get('password_recovery_grant');
        if (! is_array($grant) || ! isset($grant['challenge'], $grant['user_id'], $grant['expires_at'])
            || $grant['expires_at'] < now()->timestamp) {
            return redirect()->route('password.request')->withErrors(['code' => 'Verifica primero el código de recuperación.']);
        }
        $entry = PasswordResetCode::query()->where('challenge_id', $grant['challenge'])->where('user_id', $grant['user_id'])
            ->whereNotNull('verified_at')->whereNull('used_at')->whereNull('revoked_at')->first();
        if (! $entry || $entry->expires_at->isPast()) {
            $request->session()->forget('password_recovery_grant');

            return redirect()->route('password.request')->withErrors(['code' => 'Verifica primero el código de recuperación.']);
        }

        $user = User::findOrFail($grant['user_id']);

        return view('auth.reset-password-form', ['email' => $user->email]);
    }

    public function update(Request $request, PasswordRecovery $recovery): RedirectResponse
    {
        $grant = $request->session()->get('password_recovery_grant');
        if (! is_array($grant) || ! isset($grant['challenge'], $grant['user_id'], $grant['expires_at'])
            || $grant['expires_at'] < now()->timestamp) {
            $request->session()->forget('password_recovery_grant');

            return redirect()->route('password.request')->withErrors(['code' => 'Verifica primero el código de recuperación.']);
        }
        $passwordRules = ['required', 'confirmed', Rules\Password::defaults()];
        $entry = PasswordResetCode::query()->where('challenge_id', $grant['challenge'])->first();
        $user = $entry ? User::find($entry->user_id) : null;
        if ($user?->usesFamilyPortal()) {
            $passwordRules[] = Rules\Password::min(12);
            $passwordRules[] = 'max:72';
        }
        $validated = $request->validate(['password' => $passwordRules]);
        $recovery->reset($grant['challenge'], $validated['password']);
        $request->session()->forget(['password_recovery_grant', 'password_recovery_challenge']);

        return redirect()->route('login')->with('status', 'La contraseña se actualizó correctamente.');
    }
}
