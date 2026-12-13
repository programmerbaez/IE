@props(['title'])
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} · Sistema Académico IE</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body x-data="{ menu: false, toast: @js(session('status')), error: false, timer: null }"
      @notice.window="toast = $event.detail.message; error = !!$event.detail.error; clearTimeout(timer); timer = setTimeout(() => toast = null, 5500)">
    <header class="mobile-bar">
        <button class="soft" type="button" @click="menu = !menu" :aria-expanded="menu.toString()" aria-label="Menú"><x-lucide-menu class="icon"/></button>
        <span>Sistema Académico IE</span>
    </header>
    <aside class="sidebar bg-zinc-50/80 backdrop-blur-xl border-r border-zinc-200" :class="{ 'sidebar-open': menu }">
        <a href="{{ route('dashboard') }}" class="brand">
            <span class="brand-icon"><x-lucide-graduation-cap class="h-6 w-6" /></span>
            <span>Sistema Académico <small>Institución Educativa</small></span>
        </a>
        <nav class="sidebar-links" aria-label="Principal">
            <a @class(['selected' => request()->routeIs('dashboard')]) href="{{ route('dashboard') }}"><x-lucide-layout-grid class="icon"/> Inicio</a>
            <a @class(['selected' => request()->routeIs('statistics.*')]) href="{{ route('statistics.index') }}"><x-lucide-chart-column class="icon"/> Estadísticas</a>
            <a @class(['selected' => request()->routeIs('timetable.*')]) href="{{ route('timetable.index') }}"><x-lucide-calendar class="icon"/> Horarios</a>
            <a @class(['selected' => request()->routeIs('attendance.*')]) href="{{ route('attendance.index') }}"><x-lucide-calendar-check class="icon"/> Asistencia</a>
            @if(auth()->user()->role === 'teacher')
                <a @class(['selected' => request()->routeIs('sheets.*')]) href="{{ route('sheets.index') }}"><x-lucide-clipboard-list class="icon"/> Mis asignaturas</a>
                @if(auth()->user()->teacher?->directedGroups()->exists())
                    <a @class(['selected' => request()->routeIs('direction.*')]) href="{{ route('direction.index') }}"><x-lucide-users class="icon"/> Mi grupo</a>
                @endif
            @else
                <a @class(['selected' => request()->routeIs('direction.*')]) href="{{ route('direction.index') }}"><x-lucide-files class="icon"/> Consolidados</a>
                <a @class(['selected' => request()->routeIs('audit.*')]) href="{{ route('audit.index') }}"><x-lucide-history class="icon"/> Auditoría y trazabilidad</a>
                <a @class(['selected' => request()->routeIs('annual.*')]) href="{{ route('annual.index') }}"><x-lucide-graduation-cap class="icon"/> Cierre y promoción</a>
                <a @class(['selected' => request()->routeIs('family.admin.*')]) href="{{ route('family.admin.index') }}"><x-lucide-users class="icon"/> Portal y acudientes</a>
                <p class="nav-heading">Gestión académica</p>
                @foreach(\App\Services\AcademicCatalog::SECTIONS as $sectionKey => [$label])
                    <a @class(['selected' => request()->route('section') === $sectionKey]) href="{{ route('catalog.index', $sectionKey) }}">
                        <x-dynamic-component :component="'lucide-'.(['years'=>'calendar-days','periods'=>'calendar-range','grades'=>'layers','groups'=>'users','subjects'=>'book-open','curriculum'=>'list-tree','teachers'=>'contact','assignments'=>'clipboard-list','students'=>'graduation-cap','enrollments'=>'file-check'][$sectionKey])" class="icon"/> {{ $label }}
                    </a>
                @endforeach
                @if(auth()->user()->role === 'admin')
                    <p class="nav-heading">Sistema</p>
                    <a @class(['selected' => request()->routeIs('backups.*')]) href="{{ route('backups.index') }}"><x-lucide-database-backup class="icon"/> Copias de seguridad</a>
                @endif
            @endif
        </nav>
        <div class="account">
            <a href="{{ route('profile.edit') }}" class="account-name"><x-lucide-circle-user-round class="icon"/> {{ auth()->user()->name }}</a>
            <form method="post" action="{{ route('logout') }}">@csrf<button title="Cerrar sesión" aria-label="Cerrar sesión" class="soft"><x-lucide-log-out class="icon"/></button></form>
        </div>
    </aside>
    <main class="workspace">
        <div class="page-heading"><h1>{{ $title }}</h1>{{ $actions ?? '' }}</div>
        {{ $slot }}
    </main>
    <div x-cloak x-show="toast" x-transition role="status" class="toast" :class="{ 'toast-error': error }">
        <x-lucide-info class="icon"/><span x-text="toast"></span>
        <button type="button" @click="toast = null" aria-label="Cerrar"><x-lucide-x class="icon"/></button>
    </div>
</body>
</html>
