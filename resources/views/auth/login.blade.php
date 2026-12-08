<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión · Sistema Académico IE</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="login-screen">
    <main class="card login-card">
        <span class="brand-icon"><x-lucide-graduation-cap class="h-6 w-6"/></span>
        <h1>Sistema Académico IE</h1>
        <small>Ingresa con tu cuenta institucional.</small>
        @if (session('status'))<p class="badge green" role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())
            <div class="form-errors" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif
        <form class="login-form" method="post" action="{{ route('login') }}">
            @csrf
            <label>Correo electrónico<input name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"></label>
            <label>Contraseña<input name="password" type="password" required autocomplete="current-password"></label>
            <div class="toolbar" style="justify-content: space-between">
                <label class="remember"><input type="checkbox" name="remember"> Mantener sesión</label>
                <a href="{{ route('password.request') }}">Recuperar contraseña</a>
            </div>
            <button class="primary"><x-lucide-log-in class="icon"/> Iniciar sesión</button>
        </form>
    </main>
</body>
</html>
