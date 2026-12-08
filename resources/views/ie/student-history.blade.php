<x-ie-layout :title="'Historial académico · '.$student->display_name">
    <x-slot:actions><a class="soft" href="{{ route('catalog.index', 'students') }}">Estudiantes</a></x-slot:actions>
    @forelse($enrollments as $enrollment)
        <section class="card editor listing">
            <h2>{{ $enrollment->academicYear->year }} · {{ $enrollment->group->grade->name }} · {{ $enrollment->group->code }}</h2>
            <span class="badge muted">{{ $enrollment->status === 'retired' ? 'Retirado' : 'Matrícula activa' }}</span>
            <div class="toolbar context">
                @foreach($enrollment->academicYear->periods->sortBy('number') as $period)
                    <a class="soft" href="{{ route('reports.download', [$enrollment->group, $period, $enrollment]) }}">Boletín P{{ $period->number }}</a>
                @endforeach
            </div>
            @forelse($editions->get($enrollment->id, collect()) as $edition)
                @php($snapshot = json_decode($edition->snapshot, true, flags: JSON_THROW_ON_ERROR))
                <details class="audit-details">
                    <summary>Cierre #{{ $edition->year_closure_id }} · {{ $edition->closed_at }} · {{ \App\Services\AnnualResults::OUTCOMES[$edition->outcome] }}</summary>
                    @if($edition->reopened_at)<p>Edición conservada tras la reapertura.</p>@endif
                    @if($snapshot['decision_reason'])<p class="audit-value">{{ $snapshot['decision_reason'] }}</p>@endif
                    <p>Promedio anual {{ $snapshot['average'] ?? '—' }}</p>
                    <div class="scroll-table"><table>
                        <thead><tr><th>Materia</th><th>Área</th><th>Intensidad</th><th>Original</th><th>Definitiva</th><th>Fallas</th></tr></thead>
                        <tbody>@foreach($snapshot['subjects'] as $subject)
                            <tr><th scope="row">{{ $subject['subject_name'] }}</th><td>{{ $subject['area_name'] }}</td>
                                <td>{{ $subject['weekly_hours'] ?? '—' }}</td><td>{{ $subject['original'] ?? '—' }}</td>
                                <td>{{ $subject['final'] ?? '—' }}</td><td>{{ $subject['absences'] }}</td></tr>
                        @endforeach</tbody>
                    </table></div>
                </details>
            @empty<p>Esta matrícula aún no tiene resultados anuales consolidados.</p>@endforelse
        </section>
    @empty
        <p class="card empty">El estudiante aún no tiene matrículas.</p>
    @endforelse
</x-ie-layout>
