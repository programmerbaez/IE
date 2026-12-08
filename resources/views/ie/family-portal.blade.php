@use('App\Services\Timetable')
@use('App\Services\AnnualResults')
@php
    $nav = ['overview'=>'Inicio'];
    foreach(['grades'=>'Calificaciones','attendance'=>'Asistencia','schedule'=>'Horarios','reports'=>'Boletines','announcements'=>'Comunicados'] as $key=>$title) {
        if(in_array($key,$permissions,true)) $nav[$key] = $title;
    }
    $nav['notifications'] = 'Notificaciones';
@endphp
<x-family-layout :title="$student->first_name.' '.$student->last_name" :student="$student" :students="$students" :tabs="$nav">
    @if($current)
        <div class="toolbar context"><span class="badge blue">{{ $current->academicYear->year }}</span><span class="badge muted">{{ $current->group->grade->name }} · Grupo {{ $current->group->code }}</span>
            @if($period)<span class="badge green">{{ $period->name }}</span>@endif
            @if($current->status === 'retired')<span class="badge muted">Matrícula retirada</span>@endif
        </div>
    @else<p class="card empty context">No hay matrículas visibles para esta autorización.</p>@endif

    @if($tab === 'overview')
        <div class="tile-grid">
            @foreach($nav as $key=>$label)
                @continue($key === 'overview')
                <a class="card tile" href="{{ route('family.show',[$student->id,$key]) }}"><strong>{{ $label }}</strong>
                    @if($key === 'notifications')<span class="badge blue">{{ $notices->where('read',false)->count() }} sin leer</span>@endif
                </a>
            @endforeach
        </div>
        @if(in_array('grades',$permissions,true))
            @php $latest = $publications->first(); $snapshot = $latest ? json_decode($latest->academic_data,true) : null; @endphp
            <section class="card editor listing"><h2>Último resultado publicado</h2>
                @if($snapshot)<p>{{ $latest->period_name }} · {{ $snapshot['year'] }} · Promedio {{ $snapshot['average'] ?? '—' }}{{ $snapshot['complete'] ? '' : ' (parcial)' }}</p>
                @else<p>Todavía no hay resultados publicados.</p>@endif
            </section>
        @endif
    @endif

    @if(in_array($tab,['grades','reports'],true))
        @forelse($publications as $release)
            @php $snapshot = json_decode($release->academic_data,true,flags:JSON_THROW_ON_ERROR); @endphp
            <section class="card editor context">
                <div class="toolbar"><h2>{{ $snapshot['year'] }} · {{ $release->period_name }}</h2><span class="badge muted">Grupo {{ $snapshot['group'] }}</span></div>
                @if($tab === 'reports')
                    @if($release->has_pdf)<a class="primary" href="{{ route('family.download',[$student->id,$release->id]) }}"><x-lucide-download class="icon"/> Descargar boletín</a>
                    @else<p>Se publicaron las notas de este período. El boletín aún no está disponible.</p>@endif
                @else
                    <p>Promedio del período {{ $snapshot['average'] ?? '—' }}{{ $snapshot['complete'] ? '' : ' (parcial)' }}</p>
                    <div class="scroll-table"><table><thead><tr><th>Asignatura</th><th>Nota</th><th>Desempeño</th>@if(in_array('observations',$permissions,true))<th>Observación</th>@endif</tr></thead>
                    <tbody>@foreach($snapshot['subjects'] as $subject)
                        <tr><th scope="row">{{ $subject['name'] }}</th><td>{{ $subject['score'] ?? '—' }}</td><td>{{ $subject['performance'] ?? '—' }}</td>
                            @if(in_array('observations',$permissions,true))<td>{{ $subject['observation'] ?? '—' }}</td>@endif</tr>
                    @endforeach</tbody></table></div>
                    @if(in_array('observations',$permissions,true) && $snapshot['observation'])<p>{{ $snapshot['observation'] }}</p>@endif
                    @if($snapshot['annual'])
                        <h3 class="listing">Resultado definitivo · {{ AnnualResults::OUTCOMES[$snapshot['annual']['outcome']] }}</h3>
                        <p>Promedio anual {{ $snapshot['annual']['average'] ?? '—' }}</p>
                        <ul class="annual-checks">@foreach($snapshot['annual']['subjects'] as $subject)
                            <li>{{ $subject['name'] }} · {{ $subject['final'] ?? '—' }} @if($subject['recovery'])(recuperación aplicada · original {{ $subject['original'] }})@endif</li>
                        @endforeach</ul>
                    @endif
                @endif
            </section>
        @empty<p class="card empty">Todavía no hay publicaciones para esta autorización.</p>@endforelse
        @if($publications instanceof \Illuminate\Contracts\Pagination\Paginator){{ $publications->links() }}@endif
    @endif

    @if(in_array($tab,['attendance','overview'],true) && in_array('attendance',$permissions,true))
        <section class="card editor listing"><h2>Asistencia{{ $period ? ' · '.$period->name : '' }}</h2>
            <div class="scroll-table"><table><thead><tr><th>Modalidad o asignatura</th><th>Inasistencias sin justificar</th><th>Justificadas</th><th>Tardanzas</th><th>Asistencia</th></tr></thead>
            <tbody>@forelse($attendance as $item)
                <tr><th scope="row">{{ $item['label'] }} · {{ $item['unit'] }}</th><td>{{ $item['absent'] }}</td><td>{{ $item['excused'] }}</td>
                    <td>{{ $item['late'] }}</td><td>{{ $item['percentage'] === null ? 'Registro incompleto' : $item['percentage'].' %' }}</td></tr>
            @empty<tr><td colspan="5">No hay registros para este período.</td></tr>@endforelse</tbody></table></div>
        </section>
        @if($tab === 'attendance')
            @if($attendanceNotes->isNotEmpty())
                <section class="card editor listing"><h2>Observaciones de asistencia publicadas</h2>
                    <ul class="annual-checks">@foreach($attendanceNotes as $note)<li>{{ $note['day'] }} · {{ $note['subject_name'] ?? 'Jornada' }} · {{ $note['observation'] }}</li>@endforeach</ul>
                </section>
            @endif
            <section class="card editor listing"><h2>Justificaciones</h2>
                <ul class="annual-checks">@forelse($proofs as $proof)<li>{{ $proof->starts_on }} a {{ $proof->ends_on }} · {{ ['pending'=>'Pendiente','approved'=>'Aprobada','rejected'=>'Rechazada'][$proof->status] }}</li>
                @empty<li>No hay solicitudes registradas.</li>@endforelse</ul>
                @if($period && $current->status === 'active' && $current->academicYear->is_current && in_array('justify',$permissions,true))
                    <form class="editor-form" method="post" enctype="multipart/form-data" action="{{ route('family.justify',$student->id) }}">@csrf
                        <input type="hidden" name="period_id" value="{{ $period->id }}">
                        <div class="annual-inputs"><label>Desde<input name="starts_on" type="date" required></label><label>Hasta<input name="ends_on" type="date" required></label></div>
                        <label>Motivo<textarea name="reason" required maxlength="2000" rows="2"></textarea></label>
                        <label>Adjunto opcional (PDF, JPEG o PNG hasta 5 MB)<input name="evidence" type="file" accept=".pdf,.jpg,.jpeg,.png"></label>
                        <div><button class="primary">Enviar a revisión</button></div>
                    </form>
                @endif
            </section>
        @endif
    @endif

    @if($tab === 'schedule')
        <section class="card editor"><h2>Clases publicadas · próximos siete días</h2>
            @if($schedule->flatten(1)->isEmpty())<p>No hay clases publicadas para este grupo.</p>@endif
            @foreach($schedule as $day=>$classes)
                @if($classes->isNotEmpty())
                    <h3 class="listing">{{ $day }}</h3>
                    <ul class="annual-checks">@foreach($classes as $class)
                        <li>{{ Timetable::clock($class->starts) }}–{{ Timetable::clock($class->ends) }} · {{ $class->subject_name }} · {{ $class->responsible_name }} · {{ $rooms->get($class->school_room_id,'Sin aula asignada') }}
                            @if($class->cancelled)<span class="badge amber">Cancelada</span>@elseif($class->substitute_id)<span class="badge blue">Sustitución</span>@endif
                        </li>
                    @endforeach</ul>
                @endif
            @endforeach
        </section>
    @endif

    @if($tab === 'announcements')
        @forelse($announcements as $announcement)
            <article class="card editor context"><h2>{{ $announcement->title }}</h2><small>{{ $announcement->published_at }} · {{ $announcement->author_name }}</small>
                <p class="family-message">{{ $announcement->body }}</p>
                @if($readAnnouncements->has('announcement-'.$announcement->id))<span class="badge muted">Leído</span>
                @else<form method="post" action="{{ route('family.read',$student->id) }}">@csrf<input type="hidden" name="notice" value="announcement-{{ $announcement->id }}"><button class="soft">Marcar como leído</button></form>@endif
            </article>
        @empty<p class="card empty">No hay comunicados vigentes.</p>@endforelse
        {{ $announcements->links() }}
    @endif

    @if($tab === 'notifications')
        <div class="card editor"><h2>Notificaciones</h2>
            @forelse($notices as $id=>$notice)
                <div class="family-notice"><div><strong>{{ $notice['title'] }}</strong><p><small>{{ $notice['type'] }} · {{ $notice['date'] }}</small></p></div>
                    @if($notice['read'])<span class="badge muted">Leída</span>
                    @else<form method="post" action="{{ route('family.read',$student->id) }}">@csrf<input type="hidden" name="notice" value="{{ $id }}"><button class="soft">Marcar como leída</button></form>@endif
                </div>
            @empty<p>No hay notificaciones para este estudiante.</p>@endforelse
        </div>
    @endif
</x-family-layout>
