@use('App\Services\Timetable')
<x-ie-layout :title="$version->name">
    <x-slot:actions><div class="toolbar">
        <a class="soft" href="{{ route('timetable.index',['year'=>$year->id]) }}">Versiones</a>
        <a class="soft" href="{{ route('timetable.pdf',[$year,$version->id,...array_filter($filters)]) }}">PDF</a>
    </div></x-slot:actions>
    <p class="context">{{ $year->year }} · {{ ['draft'=>'Borrador','published'=>'Publicado','archived'=>'Archivado'][$version->state] }} · {{ $version->starts_on }} a {{ $version->ends_override ?? $version->ends_on }}</p>
    @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
    <form class="card audit-filters editor-form" method="get">
        <label>Grupo<select name="group"><option value="">{{ $admin ? 'Todos' : 'Mi horario' }}</option>@foreach($groups as $group)<option value="{{ $group->id }}" @selected(($filters['group'] ?? null)==$group->id)>{{ $group->code }}</option>@endforeach</select></label>
        <label>Jornada<select name="shift"><option value="">Todas</option>@foreach($shifts as $shift)<option value="{{ $shift->id }}" @selected(($filters['shift'] ?? null)==$shift->id)>{{ $shift->name }}</option>@endforeach</select></label>
        @if($admin)
            <label>Docente<select name="teacher"><option value="">Todos</option>@foreach($labels as $id=>$name)<option value="{{ $id }}" @selected(($filters['teacher'] ?? null)==$id)>{{ $name }}</option>@endforeach</select></label>
            <label>Aula<select name="room"><option value="">Todas</option>@foreach($plan['rooms'] as $room)<option value="{{ $room->id }}" @selected(($filters['room'] ?? null)==$room->id)>{{ $room->name }}</option>@endforeach</select></label>
        @endif
        <div class="audit-filter-actions"><button class="soft">Consultar</button></div>
    </form>
    @if($editable && $plan['blocks']->where('is_break', false)->isNotEmpty())
        <section class="card editor context">
            <h2>Agregar clase</h2>@include('ie.timetable-entry',['entry'=>null])
            <form class="editor-form" method="post" action="{{ route('timetable.generate',[$year,$version->id]) }}">@csrf
                @if(!empty($filters['group']))<input name="group" type="hidden" value="{{ $filters['group'] }}">@endif
                <div class="toolbar"><label>Jornada de la propuesta<select name="shift">@foreach($shifts as $shift)<option value="{{ $shift->id }}">{{ $shift->name }}</option>@endforeach</select></label>
                <button class="soft">Generar propuesta</button></div>
            </form>
        </section>
    @endif
    <section class="card scroll-table" @if($editable) x-data="timetableDrag" @endif>
        @if($editable)
            <form x-ref="moveForm" hidden method="post" action="{{ route('timetable.entry',[$year,$version->id]) }}">@csrf
                @foreach(['entry_id','assignment_id','school_block_id','school_room_id','weekday'] as $field)<input type="hidden" name="{{ $field }}">@endforeach
            </form>
        @endif
        <table class="timetable-grid">
            <thead><tr>@foreach(Timetable::DAYS as $day=>$label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
            <tbody><tr>@foreach(Timetable::DAYS as $day=>$label)
                <td @if($editable) @dragover.prevent @drop.prevent="drop({{ $day }})" @endif>
                    @forelse($visible->where('weekday',$day) as $entry)
                        @php $class = $plan['assignments']->get($entry->assignment_id); @endphp
                        <article class="timetable-class" @if($editable) @dragover.prevent @drop.stop.prevent="drop({{ $day }}, {{ $entry->school_block_id }})" @endif>
                            @if($editable)
                                <span class="badge muted timetable-drag" draggable="true" @dragstart="start($event, @js(['entry_id'=>$entry->id,'assignment_id'=>$entry->assignment_id,'school_block_id'=>$entry->school_block_id,'school_room_id'=>$entry->school_room_id]))" @dragend="moving = null">Arrastrar</span>
                            @endif
                            <small>{{ Timetable::clock($entry->starts) }}–{{ Timetable::clock($entry->ends) }}</small>
                            <strong>{{ $class?->subject }} · {{ $groups->find($entry->group_id)?->code ?? $class?->code }}</strong>
                            <span>{{ $labels[$entry->teacher_id] ?? '—' }}</span>
                            <small>{{ $plan['rooms']->get($entry->school_room_id)?->name ?? 'Sin aula' }}</small>
                            @if($conflicts->has($entry->id))<span class="badge amber">{{ $conflicts[$entry->id] }}</span>@endif
                            @if($editable)
                                <details><summary>Editar clase</summary>
                                    @include('ie.timetable-entry',['entry'=>$entry])
                                    <form method="post" action="{{ route('timetable.remove',[$year,$version->id,$entry->id]) }}">@csrf @method('DELETE')
                                        <button class="danger">Retirar clase</button>
                                    </form>
                                </details>
                            @elseif($admin && $version->published_at && $year->allowsEditing())
                                <details><summary>Excepción</summary>
                                    <form class="editor-form" method="post" action="{{ route('timetable.exception',[$year,$version->id,$entry->id]) }}">@csrf
                                        <label>Fecha<input type="date" name="day" required min="{{ today()->toDateString() }}"></label>
                                        <label>Acción<select name="operation"><option value="cancel">Cancelar</option><option value="substitute">Sustituir</option><option value="restore">Restaurar</option></select></label>
                                        <label>Docente sustituto<select name="teacher_id"><option value="">Selecciona…</option>@foreach($labels as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                                        <label>Motivo<input name="reason" required maxlength="500"></label><div><button class="soft">Guardar excepción</button></div>
                                    </form>
                                </details>
                            @endif
                        </article>
                    @empty<span>—</span>@endforelse
                </td>
            @endforeach</tr></tbody>
        </table>
    </section>
    @if($exceptions->isNotEmpty())
        <section class="card editor listing"><h2>Excepciones por fecha</h2>
            <ul class="annual-checks">@foreach($exceptions as $exception)
                <li>{{ $exception->day }} · {{ $exception->subject }} · {{ Timetable::clock($exception->starts) }} · {{ $exception->cancelled ? 'Cancelada' : 'Sustituye '.$labels->get($exception->teacher_id) }}
                    @if(!$exception->cancelled && $exception->day <= today()->toDateString())
                        <a class="audit-score-link" href="{{ route('attendance.group',[$exception->group_id,'day'=>$exception->day]) }}">Asistencia</a>
                    @endif
                </li>
            @endforeach</ul>
        </section>
    @endif
    @if($admin)
        @if($unassigned->isNotEmpty())
            <section class="card editor listing"><h2>Materias sin asignación docente</h2>
                <ul class="annual-checks">@foreach($unassigned as $item)
                    @continue(!empty($filters['group']) && (int)$filters['group'] !== $item->group_id)
                    <li>{{ $item->code }} · {{ $item->subject_name }}</li>
                @endforeach</ul>
            </section>
        @endif
        <section class="card scroll-table listing">
            <table>
                <thead><tr><th>Grupo</th><th>Asignatura</th><th>Docente</th><th>Minutos programados / requeridos</th><th>Pendiente</th></tr></thead>
                <tbody>@foreach($coverage as $item)
                    @php $a = $item['assignment']; @endphp
                    @continue((!empty($filters['group']) && (int)$filters['group'] !== $a->group_id) || (!empty($filters['teacher']) && (int)$filters['teacher'] !== $a->teacher_id))
                    <tr><td>{{ $a->code }}</td><th scope="row">{{ $a->subject }}</th><td>{{ $a->teacher }}</td>
                        <td>{{ $item['scheduled'] }} / {{ $item['target'] ?? 'Sin intensidad' }}</td>
                        <td>{{ $item['target'] === null ? 'Revisar plan' : max(0,$item['target']-$item['scheduled']).' min' }}</td></tr>
                @endforeach</tbody>
            </table>
        </section>
        @if($editable)
            <section class="card editor listing toolbar">
                <form class="toolbar" method="post" action="{{ route('timetable.publish',[$year,$version->id]) }}">@csrf
                    <label><input type="checkbox" name="confirm" required> Confirmo la publicación</label><button class="primary">Publicar</button>
                </form>
                <form method="post" action="{{ route('timetable.archive',[$year,$version->id]) }}">@csrf<button class="soft">Archivar borrador</button></form>
            </section>
        @endif
    @endif
</x-ie-layout>
