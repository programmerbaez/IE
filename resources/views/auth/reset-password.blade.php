<x-guest-layout>
    <section data-password-recovery data-expires-at="{{ $expiresAt }}" class="w-full">
        <h1 class="text-2xl font-semibold text-gray-900">Verifica tu correo</h1>
        <p class="mt-2 text-sm text-gray-600">Escribe o pega el código que enviamos a <strong>{{ $maskedEmail }}</strong>. Se verificará automáticamente al completarlo.</p>

        @if (session('status'))
            <p class="recovery-status mt-3" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="form-errors" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif

        <p class="mt-5 text-sm text-gray-600" role="timer">
            <span data-code-countdown>El código es válido durante 10 minutos desde su emisión.</span>
        </p>
        <form data-code-form class="login-form" method="POST" action="{{ route('password.otp.verify') }}">
            @csrf
            <input type="hidden" name="email" value="{{ old('email', $email ?? '') }}">
            <fieldset>
                <legend class="mb-2 text-sm font-medium text-gray-700">Código de 6 caracteres</legend>
                <div class="grid grid-cols-6 gap-2" role="group" aria-label="Código de verificación">
                    @foreach (range(0, 5) as $index)
                        <input data-code-digit name="code[]" type="text" inputmode="text" maxlength="1" required pattern="[A-HJ-NP-Za-hj-np-z2-9]" autocapitalize="characters" spellcheck="false" autocomplete="{{ $index === 0 ? 'one-time-code' : 'off' }}"
                            aria-label="Carácter {{ $index + 1 }} de 6" class="w-full rounded-lg border border-gray-300 p-3 text-center text-lg font-semibold uppercase focus:border-blue-600 focus:ring-2 focus:ring-blue-200"
                            @if ($index === 0) autofocus @endif>
                    @endforeach
                </div>
            </fieldset>
            <button data-code-submit class="primary" type="submit">Verificar código</button>
            <p data-code-status class="sr-only" role="status" aria-live="polite"></p>
        </form>
        <form method="POST" action="{{ route('password.otp.resend') }}" class="mt-4 text-center">
            @csrf
            <input type="hidden" name="email" value="{{ old('email', $email ?? '') }}">
            <button type="submit" class="text-sm font-medium text-blue-700 underline">Enviar un nuevo código</button>
        </form>
        <p class="mt-3 text-center text-sm text-gray-600"><a href="{{ route('password.request') }}">Cambiar correo</a></p>
    </section>
</x-guest-layout>
