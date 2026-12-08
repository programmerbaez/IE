@php
    $features = [
        ['book-open','Gestión académica','Organiza matrículas, grupos, períodos y planes de estudio.', $role === 'admin' ? route('catalog.index','enrollments') : null],
        ['clipboard-list','Calificaciones','Registra evaluaciones o consulta los resultados publicados.', $role === 'teacher' ? route('sheets.index') : null],
        ['calendar-check','Asistencia escolar','Consulta jornadas, clases y justificaciones en un mismo lugar.', in_array($role,['admin','teacher'],true) ? route('attendance.index') : null],
        ['calendar','Horarios','Revisa el calendario semanal, las aulas y las sustituciones.', in_array($role,['admin','teacher'],true) ? route('timetable.index') : null],
        ['files','Boletines académicos','Consulta los resultados del período y descarga boletines publicados.', $role === 'admin' ? route('direction.index') : null],
        ['chart-column','Estadísticas','Compara cobertura, desempeño y evolución entre períodos.', in_array($role,['admin','teacher'],true) ? route('statistics.index') : null],
        ['history','Auditoría y trazabilidad','Consulta qué cambió, cuándo y quién realizó la operación.', $role === 'admin' ? route('audit.index') : null],
        ['users','Comunidad educativa','Mantén a estudiantes y familias informados con avisos institucionales.', $role === 'admin' ? route('family.admin.index') : (in_array($role,['student','guardian'],true) ? route('family.index') : null)],
    ];
@endphp
<section id="plataforma" class="home-section home-wrap" aria-labelledby="feature-title">
    <h2 id="feature-title">Todo lo que tu institución necesita.</h2>
    <div class="home-features">
        @foreach($features as [$icon,$title,$text,$href])
            <article class="home-feature">
                <span class="home-feature-icon"><x-dynamic-component :component="'lucide-'.$icon" aria-hidden="true"/></span>
                <h3>{{ $title }}</h3>
                <p>{{ $text }}</p>
                @if($href)<a href="{{ $href }}" class="home-context" aria-label="Abrir {{ $title }}">Abrir <x-lucide-arrow-up-right aria-hidden="true"/></a>@endif
            </article>
        @endforeach
    </div>
</section>
