<form class="editor-form" method="post" action="{{ route('timetable.entry',[$year,$version->id]) }}">
    @csrf
    @if($entry)<input type="hidden" name="entry_id" value="{{ $entry->id }}">@endif
    <div class="annual-inputs">
        <label>Asignación
            <select name="assignment_id" required>
                @foreach($plan['assignments'] as $assignment)
                    @continue(!$assignment->weekly_hours || (!empty($filters['group']) && $assignment->group_id !== (int)$filters['group']))
                    <option value="{{ $assignment->id }}" @selected($entry?->assignment_id === $assignment->id)>{{ $assignment->code }} · {{ $assignment->subject }} · {{ $assignment->teacher }}</option>
                @endforeach
            </select>
        </label>
        <label>Día<select name="weekday">@foreach(\App\Services\Timetable::DAYS as $day=>$label)<option value="{{ $day }}" @selected($entry?->weekday === $day)>{{ $label }}</option>@endforeach</select></label>
        <label>Bloque<select name="school_block_id">
            @foreach($plan['blocks']->where('is_break',false) as $block)
                <option value="{{ $block->id }}" @selected($entry?->school_block_id === $block->id)>{{ $shifts[$block->school_shift_id]->name }} · {{ $block->name }} · {{ \App\Services\Timetable::clock($block->starts) }}</option>
            @endforeach
        </select></label>
        <label>Aula<select name="school_room_id"><option value="">Sin asignar</option>
            @foreach($plan['rooms'] as $room)<option value="{{ $room->id }}" @selected($entry?->school_room_id === $room->id)>{{ $room->name }}</option>@endforeach
        </select></label>
    </div>
    <div><button class="soft">{{ $entry ? 'Guardar cambios' : 'Agregar clase' }}</button></div>
</form>
