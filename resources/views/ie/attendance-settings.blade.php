@use('App\Services\AttendanceRegister')
<x-ie-layout title="Configuración de asistencia">
    <x-slot:actions><a class="soft" href="{{ route('attendance.index') }}">Volver a asistencia</a></x-slot:actions>
    @if($errors->any())<div class="form-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <nav class="segments context" aria-label="Elegir período">
        @foreach($periods as $option)
            <a class="segment {{ $period?->id === $option->id ? 'selected' : '' }}" href="{{ route('attendance.settings', $option) }}">{{ $option->academicYear->year }} · P{{ $option->number }}</a>
        @endforeach
    </nav>
    @if($period)
        @php $editable = app(AttendanceRegister::class)->configurable($period); @endphp
        <section class="card editor">
            <h2>{{ $period->academicYear->year }} · {{ $period->name }}</h2>
            @unless($editable)<p>Las reglas quedan bloqueadas cuando el período o el año se cierran.</p>@endunless
            <form method="post" action="{{ route('attendance.configure', $period) }}" class="editor-form">
                @csrf
                <fieldset class="annual-fields" @disabled(!$editable)>
                    <legend>Calendario y modalidad</legend>
                    <div class="annual-inputs">
                        <label>Primer día <input name="starts_on" type="date" required value="{{ old('starts_on', $rule?->starts_on) }}"></label>
                        <label>Último día <input name="ends_on" type="date" required value="{{ old('ends_on', $rule?->ends_on) }}"></label>
                        <label>Fuente oficial en boletines
                            <select name="source" required>
                                @foreach(AttendanceRegister::SOURCES as $key => $source)
                                    <option value="{{ $key }}" @selected(old('source', $rule?->source ?? 'manual') === $key)>{{ $source }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <input type="hidden" name="daily_enabled" value="0"><input type="hidden" name="class_enabled" value="0">
                    <label class="annual-confirm"><input type="checkbox" name="daily_enabled" value="1" @checked((bool)old('daily_enabled', $rule?->daily_enabled))> Habilitar jornada</label>
                    <label class="annual-confirm"><input type="checkbox" name="class_enabled" value="1" @checked((bool)old('class_enabled', $rule?->class_enabled))> Habilitar asignatura</label>
                </fieldset>
                <fieldset class="annual-fields" @disabled(!$editable)>
                    <legend>Indicadores</legend>
                    <p><small>Selecciona los estados que cuentan como falla. Un registro pendiente deja el porcentaje sin calcular.</small></p>
                    <div class="annual-inputs">
                        @foreach(AttendanceRegister::STATES as $key => $label)
                            @continue(in_array($key, ['present', 'pending'], true))
                            <label class="annual-confirm"><input type="checkbox" name="absence_states[]" value="{{ $key }}" @checked(in_array($key, old('absence_states', $states), true))> {{ $label }}</label>
                        @endforeach
                    </div>
                    <label>Umbral de ausentismo recurrente (opcional) <input name="alert_threshold" type="number" min="1" max="9999" value="{{ old('alert_threshold', $rule?->alert_threshold) }}"></label>
                    <label>Motivo al cambiar criterios o fuente <textarea name="reason" rows="2" maxlength="1000">{{ old('reason') }}</textarea></label>
                </fieldset>
                @if($editable)<div><button class="primary">Guardar configuración</button></div>@endif
            </form>
        </section>

        @if($rule)
            <section class="card editor listing">
                <h2>Días no lectivos</h2>
                <ul class="annual-checks">@forelse($daysOff as $day)<li>{{ $day->day }} · {{ $day->label }}</li>@empty<li>No hay días excluidos.</li>@endforelse</ul>
                @if($editable)
                    <form method="post" action="{{ route('attendance.day-off', $period) }}" class="editor-form">
                        @csrf
                        <div class="annual-inputs">
                            <label>Fecha <input name="day" type="date" required min="{{ $rule->starts_on }}" max="{{ $rule->ends_on }}"></label>
                            <label>Motivo <input name="label" required maxlength="255"></label>
                            <label>Operación <select name="cancel"><option value="1">Excluir fecha</option><option value="0">Restaurar fecha lectiva</option></select></label>
                        </div>
                        <div><button class="soft">Actualizar calendario</button></div>
                    </form>
                @endif
            </section>
        @endif
    @else
        <p class="card empty">Crea primero un año lectivo y sus períodos.</p>
    @endif
</x-ie-layout>
