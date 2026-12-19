<x-guest-layout>
    <div class="mb-4 text-sm text-gray-600">
        <h1 class="text-2xl font-semibold text-gray-900">Recupera tu contraseña</h1>
        <p class="mt-2">Ingresa tu correo institucional y te enviaremos un código de verificación.</p>
    </div>

    @if (session('status'))
        <p class="badge green" role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div class="form-errors" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif

    <form class="login-form" method="POST" action="{{ route('password.email') }}">
        @csrf
        <label for="email">Correo electrónico
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email" class="block w-full">
        </label>
        <button class="primary" type="submit">Enviar código</button>
    </form>
    <p class="mt-4 text-center text-sm text-gray-600"><a href="{{ route('login') }}">Volver a iniciar sesión</a></p>
</x-guest-layout>
