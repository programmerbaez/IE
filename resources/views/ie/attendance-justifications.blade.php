<x-ie-layout :title="'Justificaciones · '.$group->code">
    <x-slot:actions><a class="soft" href="{{ route('attendance.group', $group) }}">Volver al grupo</a></x-slot:actions>
    @if($errors->any())<div class="form-errors" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @php $available = $periods->filter(fn ($period) => $rules->has($period->id) && $period->is_active && $group->academicYear->allowsEditing()); @endphp
    @if($available->isNotEmpty() && $students->isNotEmpty())
        <section class="card editor context">
            <h2>Nueva justificación</h2>
            <form method="post" enctype="multipart/form-data" action="{{ route('attendance.justify', $group) }}" class="editor-form">
                @csrf
                <div class="annual-inputs">
                    <label>Estudiante <select name="enrollment_id" required>
                        <option value="">Selecciona…</option>
                        @foreach($students as $student)<option value="{{ $student->id }}" @selected((string)old('enrollment_id') === (string)$student->id)>{{ $student->last_name }}, {{ $student->first_name }}</option>@endforeach
                    </select></label>
                    <label>Período <select name="period_id" required>
                        @foreach($available as $period)<option value="{{ $period->id }}">{{ $period->name }}</option>@endforeach
                    </select></label>
                    <label>Desde <input type="date" name="starts_on" required max="{{ today()->toDateString() }}" value="{{ old('starts_on') }}"></label>
                    <label>Hasta <input type="date" name="ends_on" required value="{{ old('ends_on') }}"></label>
                </div>
                <label>Motivo <textarea name="reason" rows="2" required maxlength="2000">{{ old('reason') }}</textarea></label>
                <label>Observaciones <textarea name="observation" rows="2" maxlength="2000">{{ old('observation') }}</textarea></label>
                <label>Adjunto opcional (PDF, JPEG o PNG hasta 5 MB) <input type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png"></label>
                <div><button class="primary">Enviar a revisión</button></div>
            </form>
        </section>
    @endif
    <section class="card scroll-table">
        <table>
            <thead><tr><th>Estudiante</th><th>Desde y hasta</th><th>Motivo</th><th>Revisión</th></tr></thead>
            <tbody>@forelse($entries as $entry)
                <tr>
                    <th scope="row">{{ $entry->last_name }}, {{ $entry->first_name }}</th><td>{{ $entry->starts_on }} a {{ $entry->ends_on }}</td>
                    <td class="audit-value">{{ $entry->reason }}@if($entry->observation)<p>{{ $entry->observation }}</p>@endif</td>
                    <td>
                        <span class="badge muted">{{ ['pending'=>'Pendiente','approved'=>'Aprobada','rejected'=>'Rechazada'][$entry->status] }}</span>
                        @if($entry->review_observation)<p class="audit-value">{{ $entry->review_observation }}</p>@endif
                        @if(auth()->user()->role === 'admin')
                            @if($entry->attachment)<a class="soft" href="{{ route('attendance.attachment', [$group, $entry->id]) }}">Descargar adjunto privado</a>@endif
                            @if($available->contains('id', $entry->period_id))
                                <details class="audit-details">
                                    <summary>Revisar</summary>
                                    <form method="post" action="{{ route('attendance.review', [$group, $entry->id]) }}" class="editor-form">
                                        @csrf
                                        <label>Decisión <select name="status"><option value="approved">Aprobar</option><option value="rejected">Rechazar</option></select></label>
                                        <label>Observación de revisión <textarea name="observation" rows="2" maxlength="1000"></textarea></label>
                                        <div><button class="soft">Guardar revisión</button></div>
                                    </form>
                                </details>
                            @endif
                        @endif
                    </td>
                </tr>
            @empty<tr><td colspan="4">No hay justificaciones registradas.</td></tr>@endforelse</tbody>
        </table>
        @if($entries->hasPages())<div class="pagination">{{ $entries->links() }}</div>@endif
    </section>

    @if(auth()->user()->role === 'admin' && $available->contains(fn ($period) => $rules[$period->id]->source !== 'manual'))
        <section class="card editor listing">
            <h2>Ajuste excepcional de fallas oficiales</h2>
            <form method="post" action="{{ route('attendance.adjust', $group) }}" class="editor-form">
                @csrf
                <div class="annual-inputs">
                    <label>Matrícula <select name="enrollment_id" required>
                        <option value="">Selecciona…</option>
                        @foreach($students as $student)<option value="{{ $student->id }}">{{ $student->last_name }}, {{ $student->first_name }}</option>@endforeach
                    </select></label>
                    <label>Período <select name="period_id" required>
                        @foreach($available as $period)
                            @if($rules[$period->id]->source !== 'manual')<option value="{{ $period->id }}">{{ $period->name }}</option>@endif
                        @endforeach
                    </select></label>
                    <label>Unidad o asignatura <select name="subject_id">
                        <option value="">Jornadas</option>
                        @foreach($assignments as $assignment)<option value="{{ $assignment->subject_id }}">{{ $assignment->subject->name }}</option>@endforeach
                    </select></label>
                    <label>Ajuste total vigente <input name="delta" type="number" required min="-999" max="999" placeholder="0 revierte el ajuste"></label>
                </div>
                <label>Motivo <textarea name="reason" rows="2" required maxlength="1000"></textarea></label>
                <div><button class="soft">Guardar ajuste</button></div>
            </form>
        </section>
    @endif
</x-ie-layout>
