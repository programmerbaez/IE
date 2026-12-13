<x-ie-layout :title="'Grupo '.$group->code">
    <x-slot:actions><a class="soft" href="{{ route('direction.index') }}"><x-lucide-arrow-left class="icon"/> Grupos</a></x-slot:actions>
    <div class="toolbar context">
        <span class="badge blue">{{ $group->grade->name }} · {{ $group->academicYear->year }}</span>
        <span class="badge muted">{{ $group->directorTeacher?->display_name ?? 'Sin director asignado' }}</span>
        <x-period-picker :periods="$availablePeriods" :selected="$period" route-name="direction.show" :context="$group" :annual="isset($annualRows)"/>
    </div>
    @if(isset($annualRows))
        @include('ie.annual-grades', ['showSubject' => true])
    @elseif(!$period)
        <p class="card empty">Este año lectivo aún no tiene períodos.</p>
    @else
        @php $editable = $period->is_active && $group->academicYear->allowsEditing(); @endphp
        <div class="toolbar report-bar">
            <span class="badge {{ $editable ? 'green' : 'muted' }}">{{ $period->name }} · {{ $editable ? 'Abierto' : 'Solo lectura' }}</span>
            @if($reports->isNotEmpty())
                <a class="primary" href="{{ route('reports.download', [$group, $period]) }}"><x-lucide-download class="icon"/> Boletines del grupo</a>
            @endif
        </div>
        <form x-data="academicGrid" data-url="{{ route('direction.update', [$group, $period]) }}" @submit.prevent="save()" novalidate>
            @if($editable && $period->consolidated_at !== null)
                <label class="audit-reason">Motivo de la corrección
                    <textarea name="reason" rows="2" maxlength="1000" required></textarea>
                </label>
            @endif
            <section class="card scroll-table">
                <table class="sheet-table">
                    <thead><tr>
                        <th>Estudiante</th>
                        @foreach($subjects as $subject)<th title="{{ $subject->subject_name }}">{{ $subject->subject?->code ?? $subject->subject_id }}</th>@endforeach
                        <th>Promedio</th><th>Puesto</th><th>Convivencia</th><th>Observación general</th><th>Boletín</th>
                        @if($editable)<th>Guardar fila</th>@endif
                    </tr></thead>
                    <tbody>
                        @forelse($reports as $report)
                            @php $note = $report['directorNote']; @endphp
                            @php $student = $report['enrollment']->student; @endphp
                            <tr data-row="{{ $report['enrollment']->id }}" data-revision="{{ $note?->revision ?? 0 }}" @input="$el.dataset.dirty = 'true'">
                                <th scope="row">{{ $student->display_name }}</th>
                                @foreach($subjects as $subject)
                                    @php $score = $report['scores']->get($subject->subject_id)?->get($period->id); @endphp
                                    <td>
                                        @if($score && auth()->user()->role === 'admin')
                                            <a class="audit-score-link" href="{{ route('audit.score', $score) }}" aria-label="Historial de {{ $subject->subject_name }} de {{ $student->display_name }}">{{ number_format($score->numeric_score, 1) }}</a>
                                        @else
                                            {{ $score ? number_format($score->numeric_score, 1) : '—' }}
                                        @endif
                                    </td>
                                @endforeach
                                <td>{{ $report['average'] === null ? '—' : number_format($report['average'], 1) }}{{ !$report['complete'] && $report['average'] !== null ? '*' : '' }}</td>
                                <td>{{ $report['rank'] ?? '—' }}</td>
                                <td><input class="number-field" type="number" min="1" max="5" step="0.1" data-field="behavior_score"
                                           value="{{ $note ? number_format($note->behavior_score, 1, '.', '') : '' }}" aria-label="Convivencia de {{ $student->display_name }}" @disabled(!$editable)></td>
                                <td><textarea rows="1" maxlength="2000" data-field="general_observation" aria-label="Observación general de {{ $student->display_name }}" @disabled(!$editable)>{{ $note?->general_observation }}</textarea></td>
                                <td><a class="soft" href="{{ route('reports.download', [$group, $period, $report['enrollment']]) }}" aria-label="Boletín de {{ $student->display_name }}"><x-lucide-file-down class="icon"/></a></td>
                                @if($editable)<td><button type="button" class="soft" @click="save($el.closest('tr'))" :disabled="busy" aria-label="Guardar fila de {{ $student->display_name }}"><x-lucide-check class="icon"/></button></td>@endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $subjects->count() + 7 }}">Este grupo aún no tiene matrículas activas.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
            <div class="toolbar save-bar">
                <small>* Promedio parcial. El puesto requiere todas las materias calificadas.</small>
                @if($editable && $reports->isNotEmpty())
                    <button class="primary" :disabled="busy"><x-lucide-save class="icon"/> Guardar cambios</button>
                @endif
            </div>
        </form>
    @endif
</x-ie-layout>
