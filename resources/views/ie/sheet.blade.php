<x-ie-layout :title="$subjectName">
    <x-slot:actions><a class="soft" href="{{ route('sheets.index') }}"><x-lucide-arrow-left class="icon"/> Mis asignaturas</a></x-slot:actions>
    @php $editable = $period?->is_active && $group->academicYear->allowsEditing(); @endphp
    <div class="toolbar context">
        <span class="badge blue">Grupo {{ $group->display_name }}</span>
        @if($period)<span @class(['badge','green' => $editable,'muted' => !$editable])>{{ $editable ? 'Abierto' : 'Solo lectura' }}</span>@endif
        <x-period-picker :periods="$periods" :selected="$period" route-name="sheets.show" :context="$assignment" :annual="isset($annualRows)"/>
    </div>
    @if(isset($annualRows))
        @include('ie.annual-grades', ['showSubject' => false])
    @elseif(!$period)
        <p class="card empty">Este año lectivo aún no tiene períodos.</p>
    @else
        <form x-data="academicGrid" data-scale="{{ json_encode($scale ?? []) }}" data-url="{{ route('sheets.update', [$assignment, $period]) }}" @submit.prevent="save()" novalidate>
            @if($editable && $period->consolidated_at !== null)
                <label class="audit-reason">Motivo de la corrección
                    <textarea name="reason" rows="2" maxlength="1000" required></textarea>
                </label>
            @endif
            <section class="card scroll-table">
                <table class="sheet-table">
                    <thead><tr><th>Estudiante</th><th>Nota</th><th>Desempeño</th><th>{{ \App\Services\AttendanceRegister::SOURCES[$source] }}</th><th>Observación</th>@if($editable)<th>Guardar fila</th>@endif</tr></thead>
                    <tbody>
                        @forelse($enrollments as $enrollment)
                            @php $score = $enrollment->scores->first(); @endphp
                            <tr data-row="{{ $enrollment->id }}" data-revision="{{ $score?->revision ?? 0 }}" x-data="{ score: @js($score?->numeric_score !== null ? number_format($score->numeric_score, 1, '.', '') : '') }" @input="$el.dataset.dirty = 'true'">
                                <th scope="row">{{ $enrollment->student->display_name }}</th>
                                <td><input class="number-field" type="number" min="1" max="5" step="0.1" data-field="numeric_score" x-model="score"
                                           :aria-invalid="score !== '' && !validScore(score)" :class="{ invalid: score !== '' && !validScore(score) }"
                                           aria-label="Nota de {{ $enrollment->student->display_name }}" @disabled(!$editable)></td>
                                <td><span class="badge" :class="performance(score)[1]" x-text="performance(score)[0]"></span></td>
                                <td>
                                    @if($source === 'manual')
                                        <input class="number-field" type="number" min="0" max="999" step="1" required data-field="absences"
                                               value="{{ !$score ? 0 : ($score->manual_absences_recorded ? $score->absences : '') }}"
                                               aria-label="Fallas de {{ $enrollment->student->display_name }}" @disabled(!$editable)>
                                    @else
                                        <span>{{ $calculated[$enrollment->id] ?? 'Pendiente' }}</span>
                                    @endif
                                </td>
                                <td><textarea rows="1" maxlength="2000" data-field="observation" aria-label="Observación de {{ $enrollment->student->display_name }}" @disabled(!$editable)>{{ $score?->observation }}</textarea></td>
                                @if($editable)
                                    <td><button type="button" class="soft" @click="save($el.closest('tr'))" :disabled="busy" aria-label="Guardar fila de {{ $enrollment->student->display_name }}"><x-lucide-check class="icon"/></button></td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="6">Este grupo aún no tiene matrículas activas.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
            @if($editable && $enrollments->isNotEmpty())
                <div class="toolbar save-bar"><button class="primary" :disabled="busy"><x-lucide-save class="icon"/> Guardar cambios</button></div>
            @endif
        </form>
    @endif
</x-ie-layout>
