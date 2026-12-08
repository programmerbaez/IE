<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sistema Académico IE · Portal institucional</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-home">
@php
    $user = auth()->user();
    $coordinator = $user?->is_active && $user->role === 'admin';
    $teacher = $user?->is_active && $user->role === 'teacher';
    $director = $teacher && $user->teacher?->directedGroups()->exists();
    $modules = [
        ['Portal académico', 'family.index', 'Información publicada para estudiantes y acudientes autorizados.', 'Estudiantes y acudientes', $user?->is_active && $user->usesFamilyPortal()],
        ['Estadísticas', 'statistics.index', 'Indicadores y seguimiento según el perfil.', 'Coordinación y docentes', $coordinator || $teacher],
        ['Panel académico', 'dashboard', 'Inicio y accesos según el perfil.', 'Coordinación y docentes', $coordinator || $teacher],
        ['Planillas de notas', 'sheets.index', 'Notas y observaciones por asignatura y período.', 'Docentes asignados', $teacher],
        ['Asistencia', 'attendance.index', 'Jornadas, clases, justificaciones y reportes.', 'Según grupo y asignación', $coordinator || $teacher],
        ['Horarios', 'timetable.index', 'Calendario semanal, aulas y sustituciones.', 'Coordinación y docentes', $coordinator || $teacher],
        ['Consolidados y boletines', 'direction.index', 'Resultados de grupo y descarga de boletines.', 'Coordinación y dirección de grupo', $coordinator || $director],
        ['Cierre y promoción', 'annual.index', 'Definitivas, recuperaciones y nuevas matrículas.', 'Coordinación', $coordinator],
        ['Auditoría', 'audit.index', 'Historial de modificaciones y exportación.', 'Coordinación', $coordinator],
    ];
@endphp
<header class="portal-header">
    <div class="portal-container portal-nav">
        <a class="portal-brand" href="{{ route('home') }}"><span class="brand-icon"><x-lucide-graduation-cap class="h-6 w-6"/></span><span>Sistema Académico IE</span></a>
        <nav aria-label="Portada"><a href="#vistas">Vistas</a><a href="#rutas">Rutas</a><a href="#permisos">Permisos</a></nav>
        @if($coordinator || $teacher)
            <a class="primary" href="{{ route('dashboard') }}">Ir al panel <x-lucide-arrow-right class="icon"/></a>
        @elseif($user?->is_active && $user->usesFamilyPortal())
            <a class="primary" href="{{ route('family.index') }}">Mi portal <x-lucide-arrow-right class="icon"/></a>
        @elseif($user)
            <form method="post" action="{{ route('logout') }}">@csrf<button class="soft">Cerrar sesión</button></form>
        @else
            <a class="primary" href="{{ route('login') }}">Iniciar sesión <x-lucide-arrow-right class="icon"/></a>
        @endif
    </div>
</header>
<main class="portal-container">
    <section class="portal-hero" aria-labelledby="portada">
        <div>
            <p class="portal-kicker">{{ config('school.institution') }}</p>
            <h1 id="portada">Sistema<br>Académico IE</h1>
            <p>Organiza el año lectivo desde la matrícula hasta el boletín. El portal reúne horarios, asistencia, calificaciones y decisiones académicas en un mismo lugar.</p>
            <a class="soft" href="#vistas">Explorar las vistas <x-lucide-arrow-down class="icon"/></a>
        </div>
        @php
                $views = ['horario'=>'Horario', 'asistencia'=>'Asistencia', 'notas'=>'Notas', 'cierre'=>'Cierre anual'];
                $requested = request()->query('vista');
                $initial = is_string($requested) && isset($views[$requested]) ? $requested : 'horario';
        @endphp
        <div class="portal-preview" id="vistas" x-data="{ view: @js($initial) }">
            <div class="portal-preview-head"><h2>Vistas del sistema</h2><span class="badge muted">Datos ficticios</span></div>
            <nav class="segments portal-tabs" aria-label="Vistas de ejemplo">
                @foreach($views as $key=>$label)
                    <a href="{{ route('home',['vista'=>$key]).'#vistas' }}" class="segment"
                       @click.prevent="view = @js($key)" :class="{ selected: view === @js($key) }" @if($initial === $key) aria-current="true" @endif :aria-current="view === @js($key) ? 'true' : null">{{ $label }}</a>
                @endforeach
            </nav>
            <div class="portal-demo" x-show="view === 'horario'" @if($initial !== 'horario') style="display:none" @endif>
                <h3>Horario semanal <small>Grupo 1001</small></h3>
                <div class="portal-week">
                    @foreach(['Lun'=>'Matemáticas','Mar'=>'Ciencias','Mié'=>'Lengua','Jue'=>'Matemáticas','Vie'=>'Inglés'] as $day=>$subject)
                        <div><span>{{ $day }}</span><div><small>08:00</small><strong>{{ $subject }}</strong></div></div>
                    @endforeach
                </div>
                <p>Consulta clases, aulas y sustituciones por fecha.</p>
            </div>
            <div class="portal-demo" x-show="view === 'asistencia'" @if($initial !== 'asistencia') style="display:none" @endif>
                <h3>Asistencia de clase <small>Matemáticas</small></h3>
                <table><thead><tr><th>Estudiante</th><th>Estado</th></tr></thead><tbody>
                    <tr><td>Andrea M.</td><td><span class="badge green">Presente</span></td></tr>
                    <tr><td>Gabriel R.</td><td><span class="badge amber">Llegada tarde</span></td></tr>
                    <tr><td>Lucía P.</td><td><span class="badge muted">Pendiente</span></td></tr>
                </tbody></table>
                <p>Registra estados por jornada o clase y revisa las justificaciones.</p>
            </div>
            <div class="portal-demo" x-show="view === 'notas'" @if($initial !== 'notas') style="display:none" @endif>
                <h3>Planilla de notas <small>Período 2</small></h3>
                <table><thead><tr><th>Estudiante</th><th>Nota</th><th>Desempeño</th></tr></thead><tbody>
                    <tr><td>Andrea M.</td><td>4,8</td><td><span class="badge blue">Superior</span></td></tr>
                    <tr><td>Gabriel R.</td><td>4,2</td><td><span class="badge green">Alto</span></td></tr>
                    <tr><td>Lucía P.</td><td>3,5</td><td><span class="badge amber">Básico</span></td></tr>
                </tbody></table>
                <p>Consulta calificaciones, desempeño y observaciones por período.</p>
            </div>
            <div class="portal-demo" x-show="view === 'cierre'" @if($initial !== 'cierre') style="display:none" @endif>
                <h3>Resultados definitivos <small>Grado décimo</small></h3>
                <table><thead><tr><th>Estudiante</th><th>Promedio</th><th>Resultado</th></tr></thead><tbody>
                    <tr><td>Andrea M.</td><td>4,6</td><td><span class="badge green">Promovida</span></td></tr>
                    <tr><td>Gabriel R.</td><td>4,0</td><td><span class="badge blue">Por confirmar</span></td></tr>
                    <tr><td>Lucía P.</td><td>—</td><td><span class="badge muted">Pendiente</span></td></tr>
                </tbody></table>
                <p>Revisa definitivas y confirma decisiones antes de consolidar el año.</p>
            </div>
        </div>
    </section>
    <section id="rutas" class="portal-section">
        <h2>Rutas del portal</h2>
        <div class="portal-route-list">
            @foreach($modules as [$name,$route,$description,$permission,$canOpen])
                <div class="portal-route">
                    <div><h3>{{ $name }}</h3><p>{{ $description }}</p></div>
                    <div><code>{{ parse_url(route($route), PHP_URL_PATH) }}</code><small>{{ $permission }}</small></div>
                    @if($canOpen)<a class="soft" href="{{ route($route) }}" aria-label="Abrir {{ $name }}"><x-lucide-arrow-up-right class="icon"/></a>@endif
                </div>
            @endforeach
        </div>
    </section>
    <section id="permisos" class="portal-section">
        <h2>Permisos por perfil</h2>
        <div class="portal-roles">
            <article class="card"><x-lucide-settings class="icon"/><h3>Coordinación</h3><p>Administra catálogos, matrículas y horarios. Revisa justificaciones, consolida resultados y consulta la auditoría. Reabrir un año requiere un permiso adicional.</p></article>
            <article class="card"><x-lucide-clipboard-list class="icon"/><h3>Docencia</h3><p>Consulta su horario y registra notas y asistencia en sus asignaciones autorizadas. La edición depende del estado del período y del año.</p></article>
            <article class="card"><x-lucide-users class="icon"/><h3>Dirección de grupo</h3><p>Un docente con grupo a cargo consulta su consolidado, registra la asistencia general, presenta justificaciones y descarga los boletines de ese grupo.</p></article>
        </div>
    </section>
</main>
<footer class="portal-container portal-footer"><span>Sistema Académico IE</span><a href="#portada">Volver arriba ↑</a></footer>
</body>
</html>
