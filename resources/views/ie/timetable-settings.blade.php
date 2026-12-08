@use('App\Services\Timetable')
<x-ie-layout :title="'Configuración de horarios · '.$year->year">
    <x-slot:actions><a class="soft" href="{{ route('timetable.index',['year'=>$year->id]) }}">Volver a horarios</a></x-slot:actions>
    @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
    <section class="card editor context">
        <h2>Jornadas y bloques</h2>
        @foreach($shifts as $shift)
            <p><strong>{{ $shift->name }}</strong> · {{ Timetable::clock($shift->starts) }}–{{ Timetable::clock($shift->ends) }} · {{ collect(json_decode($shift->days,true))->map(fn($day)=>Timetable::DAYS[$day])->implode(', ') }}</p>
            <ul class="annual-checks">@foreach($blocks->get($shift->id,collect()) as $block)<li>{{ $block->name }} · {{ Timetable::clock($block->starts) }}–{{ Timetable::clock($block->ends) }}{{ $block->is_break ? ' · Descanso' : '' }}</li>@endforeach</ul>
        @endforeach
        @if($year->allowsEditing())
            <form class="editor-form" method="post" action="{{ route('timetable.configure',[$year,'shift']) }}">@csrf
                <div class="annual-inputs">
                    <label>Nombre de jornada<input name="name" required maxlength="80"></label>
                    <label>Inicio<input type="time" name="starts" required></label><label>Fin<input type="time" name="ends" required></label>
                </div>
                <fieldset class="annual-inputs"><legend>Días lectivos</legend>
                    @foreach(Timetable::DAYS as $day=>$label)<label class="annual-confirm"><input type="checkbox" name="days[]" value="{{ $day }}">{{ $label }}</label>@endforeach
                </fieldset>
                <div><button class="soft">Crear jornada</button></div>
            </form>
            @if($shifts->isNotEmpty())
                <form class="editor-form" method="post" action="{{ route('timetable.configure',[$year,'block']) }}">@csrf
                    <div class="annual-inputs">
                        <label>Jornada<select name="school_shift_id">@foreach($shifts as $shift)<option value="{{ $shift->id }}">{{ $shift->name }}</option>@endforeach</select></label>
                        <label>Nombre del bloque<input name="name" required maxlength="80"></label>
                        <label>Inicio<input type="time" name="starts" required></label><label>Fin<input type="time" name="ends" required></label>
                        <label>Tipo<select name="is_break"><option value="0">Clase</option><option value="1">Descanso</option></select></label>
                    </div><div><button class="soft">Agregar bloque</button></div>
                </form>
            @endif
        @endif
    </section>
    <section class="card editor context">
        <h2>Aulas y espacios</h2>
        <ul class="annual-checks">@foreach($rooms as $room)<li>{{ $room->name }} · {{ $groups->find($room->group_id)?->code ?? 'Compartida' }}</li>@endforeach</ul>
        @if($year->allowsEditing())
            <form class="editor-form" method="post" action="{{ route('timetable.configure',[$year,'room']) }}">@csrf
                <div class="annual-inputs">
                    <label>Nombre del aula<input name="name" required maxlength="80"></label>
                    <label>Restricción<select name="group_id"><option value="">Cualquier grupo</option>@foreach($groups as $group)<option value="{{ $group->id }}">Grupo {{ $group->code }}</option>@endforeach</select></label>
                </div><div><button class="soft">Agregar aula</button></div>
            </form>
        @endif
    </section>
    <section class="card editor context">
        <h2>Disponibilidad y restricciones docentes</h2>
        <p><small>Si defines ventanas disponibles para un docente, sus clases deben quedar dentro de ellas. Los intervalos bloqueados siempre se excluyen.</small></p>
        @foreach($windows as $window)
            <div class="toolbar">
                <span>{{ $teachers->find($window->teacher_id)?->display_name }} · {{ Timetable::DAYS[$window->weekday] }} · {{ Timetable::clock($window->starts) }}–{{ Timetable::clock($window->ends) }} · {{ $window->available ? 'Disponible' : 'Bloqueado' }}</span>
                @if($year->allowsEditing())<form method="post" action="{{ route('timetable.availability.delete',[$year,$window->id]) }}">@csrf @method('DELETE')<button class="soft">Quitar ventana</button></form>@endif
            </div>
        @endforeach
        @if($year->allowsEditing())
            <form class="editor-form" method="post" action="{{ route('timetable.configure',[$year,'availability']) }}">@csrf
                <div class="annual-inputs">
                    <label>Docente<select name="teacher_id">@foreach($teachers as $teacher)<option value="{{ $teacher->id }}">{{ $teacher->display_name }}</option>@endforeach</select></label>
                    <label>Día<select name="weekday">@foreach(Timetable::DAYS as $day=>$label)<option value="{{ $day }}">{{ $label }}</option>@endforeach</select></label>
                    <label>Inicio<input type="time" name="starts" required></label><label>Fin<input type="time" name="ends" required></label>
                    <label>Tipo<select name="available"><option value="1">Disponible</option><option value="0">Bloqueado</option></select></label>
                </div><div><button class="soft">Agregar ventana</button></div>
            </form>
        @endif
    </section>
</x-ie-layout>
