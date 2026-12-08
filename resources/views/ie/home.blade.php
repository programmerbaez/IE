<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sistema Académico IE</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="login-screen">
    <main class="card landing-card">
        <span class="brand-icon"><x-lucide-graduation-cap class="h-6 w-6"/></span>
        <h1>Sistema Académico IE</h1>
        <p>{{ config('school.institution') }}</p>
        <p class="landing-description">Portal institucional para gestionar calificaciones, asistencia y boletines académicos.</p>
        @auth
            <a class="primary" href="{{ route('dashboard') }}"><x-lucide-layout-grid class="icon"/> Ir al panel</a>
        @else
            <a class="primary" href="{{ route('login') }}"><x-lucide-log-in class="icon"/> Iniciar sesión</a>
        @endauth
    </main>
</body>
</html>
