@if($year->allowsEditing())
    <section class="card editor">
        <h2>Recuperaciones disponibles</h2>
        @php $available = false; @endphp
        @foreach($preview['items'] as $enrollmentId => $item)
            @continue($item['recommendation'] === 'retired')
            @foreach($item['subjects'] as $subject)
                @continue(!$subject['can_recover'])
                @php $available = true; @endphp
                <details class="audit-details">
                    <summary>{{ $item['student_name'] }} · {{ $item['group_code'] }} · {{ $subject['subject_name'] }} · Original {{ $subject['raw'] }}</summary>
                    <form method="post" action="{{ route('annual.recover', $enrollmentId) }}" class="editor-form">
                        @csrf
                        <input type="hidden" name="subject_id" value="{{ $subject['subject_id'] }}">
                        <input type="hidden" name="version" value="{{ app(\App\Services\AcademicClosing::class)->recoveryVersion($subject, $preview['policy']) }}">
                        <div class="annual-inputs">
                            <label>Nota de recuperación<input type="number" name="score" required min="1" max="5" step="0.01"></label>
                            <label>Fecha<input type="date" name="performed_on" required max="{{ now()->toDateString() }}"></label>
                        </div>
                        <label>Observación<textarea name="observation" rows="2" maxlength="2000" required></textarea></label>
                        <p><small>Se registra como responsable el docente asignado a la materia en el grupo.</small></p>
                        <div><button class="soft">Registrar intento</button></div>
                    </form>
                </details>
            @endforeach
        @endforeach
        @unless($available)<p>No hay materias elegibles para recuperación.</p>@endunless
    </section>
@endif
<section class="card scroll-table listing">
    <table>
        <thead><tr><th>Estudiante</th><th>Materia</th><th>Original</th><th>Recuperación</th><th>Resultado</th><th>Fecha</th><th>Responsable</th><th>Observación</th></tr></thead>
        <tbody>@forelse($recoveries as $entry)
            <tr><th scope="row">{{ $preview['items'][$entry->enrollment_id]['student_name'] ?? $entry->enrollment_id }}</th>
                <td>{{ $entry->subject_name }}</td><td>{{ $entry->original_score }}</td><td>{{ $entry->recovery_score }}</td>
                <td>{{ $entry->passed ? 'Aprobada' : 'No aprobada' }}</td><td>{{ $entry->performed_on }}</td>
                <td>{{ $entry->teacher_name }}</td><td class="audit-value">{{ $entry->observation }}</td></tr>
        @empty<tr><td colspan="8">No se han registrado recuperaciones.</td></tr>@endforelse</tbody>
    </table>
</section>
