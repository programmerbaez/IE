@if(!$year->finalized_at && $preview['issues'])
    <ul class="card editor annual-checks">@foreach($preview['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
@endif
<section class="card scroll-table">
    <table>
        <thead><tr><th>Estudiante</th><th>Grupo</th><th>Promedio anual</th><th>Resultado preliminar</th><th>Decisión</th><th>Detalle</th></tr></thead>
        <tbody>
            @forelse($preview['items'] as $enrollmentId => $item)
                <tr>
                    <th scope="row"><a class="audit-score-link" href="{{ route('annual.history', $item['student_id']) }}">{{ $item['student_name'] }}</a></th>
                    <td>{{ $item['group_code'] }}</td><td>{{ $item['average'] ?? '—' }}</td>
                    <td>{{ \App\Services\AnnualResults::OUTCOMES[$item['recommendation']] }}</td>
                    <td>{{ $item['decision'] ? \App\Services\AnnualResults::OUTCOMES[$item['decision']] : '—' }}</td>
                    <td>
                        <details class="audit-details">
                            <summary>Definitivas y decisión</summary>
                            @foreach($item['issues'] as $issue)<p>{{ $issue }}</p>@endforeach
                            @foreach($item['criteria'] as $criterion)<p>{{ $criterion }}</p>@endforeach
                            <table>
                                <thead><tr><th>Materia</th><th>Ponderada</th><th>Original oficial</th><th>Definitiva</th><th>Desempeño</th></tr></thead>
                                <tbody>@foreach($item['subjects'] as $subject)
                                    <tr><th scope="row">{{ $subject['subject_name'] }}</th><td>{{ $subject['raw'] ?? '—' }}</td><td>{{ $subject['original'] ?? '—' }}</td><td>{{ $subject['final'] ?? '—' }}</td><td>{{ $subject['performance'] ?? '—' }}</td></tr>
                                @endforeach</tbody>
                            </table>
                            @if($item['decision_reason'])<p class="audit-value">{{ $item['decision_reason'] }}</p>@endif
                            @if($year->allowsEditing() && !in_array($item['recommendation'], ['pending','retired'], true) && ($item['recommendation'] !== 'recovery_pending' || ($preview['policy']['exceptions_enabled'] ?? false)))
                                <form method="post" action="{{ route('annual.decide', $enrollmentId) }}" class="editor-form">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ app(\App\Services\AcademicClosing::class)->decisionVersion($item) }}">
                                    <label>Decisión de coordinación
                                        <select name="outcome" required>
                                            <option value="">Selecciona…</option>
                                            @php $choices = ($preview['policy']['exceptions_enabled'] ?? false) ? [$item['grade_level'] === 11 ? 'graduated' : 'promoted', 'not_promoted', 'special'] : [$item['recommendation']]; @endphp
                                            @foreach($choices as $outcome)
                                                <option value="{{ $outcome }}" @selected($item['decision'] === $outcome)>{{ \App\Services\AnnualResults::OUTCOMES[$outcome] }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    @if($preview['policy']['exceptions_enabled'] ?? false)
                                        @if(!empty($preview['policy']['exception_notes']))<p class="audit-value">{{ $preview['policy']['exception_notes'] }}</p>@endif
                                    <label>Justificación para una decisión excepcional<textarea name="reason" maxlength="1000" rows="2">{{ $item['decision_reason'] }}</textarea></label>
                                    @endif
                                    <div><button class="soft">Guardar decisión</button></div>
                                </form>
                            @endif
                        </details>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">Aún no hay matrículas para este año.</td></tr>
            @endforelse
        </tbody>
    </table>
</section>
