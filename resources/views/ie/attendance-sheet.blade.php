@use('App\Services\AttendanceRegister')
<x-ie-layout :title="$session->subject_name ?? 'Jornada escolar'">
    <x-slot:actions><a class="soft" href="{{ route('attendance.group', $group) }}"><x-lucide-arrow-left class="icon"/> Volver al grupo</a></x-slot:actions>
    <div class="toolbar context">
        <span class="badge blue">Grupo {{ $group->code }}</span>
        <span class="badge muted">{{ $session->day }} · {{ $period->name }} · Bloque {{ $session->slot }}</span>
        <span class="badge muted">{{ $session->responsible_name }}</span>
        @unless($editable)<span class="badge amber">Solo lectura</span>@endunless
    </div>
    <form x-data="attendanceGrid" data-url="{{ route('attendance.save', [$group, $session->id]) }}" @submit.prevent="save()"
          @beforeunload.window="if (hasChanges()) { $event.preventDefault(); $event.returnValue = '' }" novalidate>
        @if($editable)
            <section class="card editor toolbar context attendance-actions">
                <button type="button" class="soft" @click="markPresent" :disabled="busy"><x-lucide-check-check class="icon"/> Marcar todos como presentes</button>
                <label class="editor-form">Motivo para correcciones <input name="reason" maxlength="1000" data-consolidated="{{ $period->consolidated_at !== null ? 1 : 0 }}"></label>
                <span role="status" class="badge amber" x-show="dirty > 0" x-text="dirty + ' filas sin guardar'" x-cloak></span>
            </section>
        @endif
        <section class="card scroll-table">
            <table class="sheet-table attendance-table">
                <thead><tr><th>Estudiante</th><th>Estado</th><th>Observación</th>@if($editable)<th>Guardar fila</th>@endif</tr></thead>
                <tbody>@forelse($marks as $mark)
                    <tr data-row="{{ $mark->enrollment_id }}" data-revision="{{ $mark->revision }}" @input="markDirty($el)" @change="markDirty($el)">
                        <th scope="row">{{ $mark->last_name }}, {{ $mark->first_name }}</th>
                        <td>
                            <select data-field="status" @disabled(!$editable) aria-label="Asistencia de {{ $mark->first_name }} {{ $mark->last_name }}">
                                @foreach(AttendanceRegister::STATES as $code => $label)<option value="{{ $code }}" @selected($mark->status === $code)>{{ $label }}</option>@endforeach
                            </select>
                        </td>
                        <td><textarea data-field="observation" rows="1" maxlength="1000" @disabled(!$editable) aria-label="Observación de {{ $mark->first_name }} {{ $mark->last_name }}">{{ $mark->observation }}</textarea></td>
                        @if($editable)<td><button type="button" class="soft" @click="save($el.closest('tr'))" :disabled="busy" aria-label="Guardar asistencia de {{ $mark->first_name }} {{ $mark->last_name }}"><x-lucide-save class="icon"/></button></td>@endif
                    </tr>
                @empty<tr><td colspan="4">No hay estudiantes en esta planilla.</td></tr>@endforelse</tbody>
            </table>
        </section>
        @if($editable)<div class="toolbar save-bar"><button class="primary" :disabled="busy"><x-lucide-save class="icon"/> Guardar cambios</button></div>@endif
    </form>
</x-ie-layout>
