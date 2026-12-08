<x-ie-layout :title="'Asistencia · '.$group->code">
    <x-slot:actions>
        <div class="toolbar">
            <a class="soft" href="{{ route('attendance.index') }}">Grupos</a>
            <a class="soft" href="{{ route('attendance.report', $group) }}"><x-lucide-chart-column class="icon"/> Reportes</a>
            @if($canDaily)<a class="soft" href="{{ route('attendance.justifications', $group) }}">Justificaciones</a>@endif
        </div>
    </x-slot:actions>
    @php $open = $periods->first(fn ($period) => $period->is_active && $group->academicYear->allowsEditing() && $rules->has($period->id)); @endphp
    @if($errors->any())<div class="form-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif

    <section class="card editor context">
        <h2>Clases del horario publicado</h2>
        <form method="get" class="editor-form" action="{{ route('attendance.group', $group) }}">
            <label>Fecha <input type="date" name="day" value="{{ $day }}" max="{{ today()->toDateString() }}" required></label>
            <div><button class="soft">Consultar clases</button></div>
        </form>
        @forelse($planned as $class)
            <div class="toolbar context">
                <span>{{ \App\Services\Timetable::clock($class->starts) }}–{{ \App\Services\Timetable::clock($class->ends) }} · {{ $class->subject_name }} · {{ $class->responsible_name }}</span>
                @if($class->cancelled)<span class="badge amber">Cancelada</span>
                @else
                    @if($class->substitute_id)<span class="badge blue">Sustitución</span>@endif
                    @if($open && $rules[$open->id]->class_enabled && (auth()->user()->role === 'admin' || auth()->id() === $class->responsible_user_id))
                        <form method="post" action="{{ route('attendance.start', $group) }}" class="toolbar">
                            @csrf
                            <input type="hidden" name="period_id" value="{{ $open->id }}">
                            <input type="hidden" name="day" value="{{ $day }}">
                            <input type="hidden" name="timetable_entry_id" value="{{ $class->id }}">
                            @if($open->consolidated_at)<input name="reason" required maxlength="1000" aria-label="Motivo" placeholder="Motivo del registro">@endif
                            <button class="soft">Abrir asistencia</button>
                        </form>
                    @endif
                @endif
            </div>
        @empty<p>No hay clases programadas visibles en esta fecha.</p>@endforelse
    </section>

    @if($open && (($rules[$open->id]->daily_enabled && $canDaily) || ($rules[$open->id]->class_enabled && $assignments->isNotEmpty())))
        <section class="card editor">
            <h2>Abrir planilla · {{ $group->academicYear->year }} · {{ $open->name }}</h2>
            <form method="post" action="{{ route('attendance.start', $group) }}" class="editor-form">
                @csrf
                <input type="hidden" name="period_id" value="{{ $open->id }}">
                <div class="annual-inputs">
                    <label>Fecha <input type="date" name="day" required min="{{ $rules[$open->id]->starts_on }}" max="{{ min(today()->toDateString(), $rules[$open->id]->ends_on) }}" value="{{ old('day', min(today()->toDateString(), $rules[$open->id]->ends_on)) }}"></label>
                    <label>Asignatura o jornada
                        <select name="subject_id" @required(!$canDaily || !$rules[$open->id]->daily_enabled)>
                            @if($canDaily && $rules[$open->id]->daily_enabled)<option value="">Jornada escolar</option>
                            @else <option value="">Selecciona una asignatura…</option> @endif
                            @if($rules[$open->id]->class_enabled)
                                @foreach($assignments as $assignment)<option value="{{ $assignment->subject_id }}" @selected((string)old('subject_id') === (string)$assignment->subject_id)>{{ $assignment->subject->name }}</option>@endforeach
                            @endif
                        </select>
                    </label>
                    <label>Sesión o bloque <input type="number" name="slot" min="1" max="24" required value="{{ old('slot', 1) }}"></label>
                </div>
                @if($open->consolidated_at)
                    <label>Motivo del registro en un período consolidado <textarea name="reason" rows="2" maxlength="1000" required>{{ old('reason') }}</textarea></label>
                @endif
                <div><button class="primary"><x-lucide-clipboard-check class="icon"/> Abrir planilla</button></div>
            </form>
        </section>
    @else
        <p class="card empty">No hay una modalidad de registro habilitada para ti en el período abierto.</p>
    @endif

    <section class="card scroll-table listing">
        <table>
            <thead><tr><th>Fecha</th><th>Período</th><th>Modalidad o asignatura</th><th>Bloque</th><th>Responsable</th><th></th></tr></thead>
            <tbody>@forelse($sessions as $session)
                <tr><td>{{ $session->day }}</td><td>{{ $session->period_name }}</td><th scope="row">{{ $session->subject_name ?? 'Jornada escolar' }}</th>
                    <td>{{ $session->slot }}</td><td>{{ $session->responsible_name }}</td>
                    <td><a class="soft" href="{{ route('attendance.sheet', [$group, $session->id]) }}">Consultar planilla</a></td>
                </tr>
            @empty<tr><td colspan="6">No hay planillas para este grupo.</td></tr>@endforelse</tbody>
        </table>
        @if($sessions->hasPages())<div class="pagination">{{ $sessions->links() }}</div>@endif
    </section>
</x-ie-layout>
