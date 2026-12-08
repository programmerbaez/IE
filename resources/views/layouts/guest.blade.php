<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sistema Académico IE</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="login-screen">
    <main class="card login-card">
        <a class="brand-icon mb-5" href="{{ route('login') }}" aria-label="Volver al inicio de sesión"><x-lucide-graduation-cap class="h-6 w-6"/></a>
        {{ $slot }}
    </main>
</body>
</html>
