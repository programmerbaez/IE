@php
    $user = auth()->user();
    $role = $user?->is_active ? $user->role : null;
    [$access, $destination] = match ($role) {
        'admin' => ['Ir al panel', 'dashboard'],
        'teacher' => ['Mi espacio docente', 'dashboard'],
        'student' => ['Mi portal', 'family.index'],
        'guardian' => ['Mi portal familiar', 'family.index'],
        default => $user ? ['Cerrar sesión', 'logout'] : ['Iniciar sesión', 'login'],
    };
    $institution = config('school.institution');
    $emblem = config('school.logo');
    $logo = is_string($emblem) && preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:png|webp|svg|jpe?g)$~D', $emblem)
        && is_file(public_path($emblem)) ? url('/'.$emblem) : null;
    if (config('school.restored') && $emblem) {
        $logo = route('school.logo');
    }
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>Sistema Académico IE · {{ $institution }}</title>
    <script>
        try {
            const value = localStorage.getItem('ie-home-theme');
            if (value === 'light' || value === 'dark') document.documentElement.dataset.theme = value;
        } catch {}
    </script>
    @vite(['resources/css/home.css', 'resources/js/home.js'])
</head>
<body class="ie-home">
    <a class="home-skip" href="#contenido">Saltar al contenido</a>
    @include('components.home.header')
    <main id="contenido" tabindex="-1">
        @include('components.home.hero')
        @include('components.home.features')
        @include('components.home.community')
        <section class="home-wrap home-close">
            <div>
                <h2>Tu comunidad educativa, en un solo lugar.</h2>
                <p>Organización, seguimiento y continuidad académica.</p>
            </div>
            <x-home.access :destination="$destination" :label="$user ? $access : 'Acceder a la plataforma'" />
        </section>
    </main>
    @include('components.home.footer')
</body>
</html>
