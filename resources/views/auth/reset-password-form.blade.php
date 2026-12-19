<x-guest-layout>
    <section x-data="{ showPassword: false, showConfirmation: false }" class="w-full">
        <h1 class="text-2xl font-semibold text-gray-900">Crea una contraseña nueva</h1>
        <p class="mt-2 text-sm text-gray-600">Elige una contraseña segura para volver a tu cuenta.</p>

        @if (session('status'))
            <p class="badge green mt-3" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="form-errors" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif

        <form class="login-form" method="POST" action="{{ route('password.otp.update') }}">
            @csrf
            <input type="hidden" name="email" value="{{ old('email', $email ?? '') }}">
            <label for="password">Nueva contraseña</label>
            <div class="relative">
                <input id="password" name="password" :type="showPassword ? 'text' : 'password'" required autocomplete="new-password"
                    aria-describedby="password-requirements" class="block w-full rounded-lg border border-gray-300 p-3 pr-16">
                <button type="button" @click="showPassword = !showPassword" :aria-pressed="showPassword" class="absolute right-3 top-3 text-sm text-blue-700">
                    <span x-text="showPassword ? 'Ocultar' : 'Mostrar'"></span>
                </button>
            </div>
            <ul id="password-requirements" class="list-disc pl-5 text-xs leading-5 text-gray-600">
                <li>Al menos 8 caracteres</li>
                <li>Incluye letras y números para mayor seguridad</li>
            </ul>
            <label for="password_confirmation">Confirma tu contraseña</label>
            <div class="relative">
                <input id="password_confirmation" name="password_confirmation" :type="showConfirmation ? 'text' : 'password'" required autocomplete="new-password" class="block w-full rounded-lg border border-gray-300 p-3 pr-16">
                <button type="button" @click="showConfirmation = !showConfirmation" :aria-pressed="showConfirmation" class="absolute right-3 top-3 text-sm text-blue-700">
                    <span x-text="showConfirmation ? 'Ocultar' : 'Mostrar'"></span>
                </button>
            </div>
            <button class="primary" type="submit">Guardar contraseña</button>
        </form>
    </section>
</x-guest-layout>
