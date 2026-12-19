<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PasswordRecovery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    public function store(Request $request, PasswordRecovery $recovery): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $challenge = $recovery->requestCode($validated['email'], (string) $request->ip());
        if ($challenge) {
            $request->session()->put('password_recovery_challenge', $challenge);

            return redirect()->route('password.otp.form')->with('status', 'Si el correo está habilitado para recuperación, recibirás un código.');
        }

        return back()->with('status', 'Si el correo está habilitado para recuperación, recibirás un código.');
    }
}
