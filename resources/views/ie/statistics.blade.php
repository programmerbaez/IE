@use('App\Services\AcademicStatistics')
@use('App\Services\AnnualResults')
<x-ie-layout :title="$admin ? 'Gestión académica' : 'Estadísticas docentes'">
    @if($errors->any())<div class="form-errors" role="alert">{{ $errors->first() }}</div>@endif
    <form method="get" action="{{ route('statistics.index') }}" class="card audit-filters editor-form" x-data>
        <label>Año lectivo<select name="year" @change="for (const field of ['period','grade','group','subject','area','teacher']) { const input = $el.form.elements.namedItem(field); if (input) input.value = ''; }">
            @foreach($years as $option)<option value="{{ $option->id }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach
        </select></label>
        <label>Período<select name="period"><option value="">Período del año seleccionado</option>
            @foreach($periods as $option)<option value="{{ $option->id }}" @selected(($filters['period'] ?? null) == $option->id)>{{ $option->name }}</option>@endforeach
        </select></label>
        @foreach(['grade'=>['Grado','grade_name'],'group'=>['Grupo','code'],'subject'=>['Asignatura','subject_name'],'area'=>['Área','area'],'teacher'=>['Docente','teacher_name']] as $field=>[$label,$text])
            @continue($field === 'teacher' && !$admin)
            <label>{{ $label }}<select name="{{ $field }}"><option value="">Todos</option>
                @foreach($options->whereNotNull($field)->unique($field)->sortBy($text,SORT_NATURAL) as $option)
                    <option value="{{ $option->{$field} }}" @selected(($filters[$field] ?? null) == $option->{$field})>{{ $option->{$text} }}</option>
                @endforeach
            </select></label>
        @endforeach
        <label>Matrícula<select name="status">
            @foreach(['active'=>'Activas','retired'=>'Retiradas','all'=>'Todas'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['status'] ?? 'all') === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Orden de tablas<select name="sort">
            @foreach(['average'=>'Promedio','coverage'=>'Cobertura','name'=>'Nombre'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['sort'] ?? 'average') === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <div class="toolbar audit-filter-actions"><button class="primary">Aplicar filtros</button><a class="soft" href="{{ route('statistics.index') }}">Limpiar</a></div>
    </form>
    @unless(isset($summary))
        <p class="card empty">No hay períodos para mostrar estadísticas.</p>
    @else
        @php
            $marks = $summary['grades'];
            $coverage = AcademicStatistics::ratio($marks->recorded,$marks->expected);
            $passing = $summary['minimum'] === null ? null : AcademicStatistics::ratio($marks->approved,$marks->recorded);
            $complete = $period->consolidated_at !== null && !$period->is_active && $coverage === 100.0;
            $params = array_replace($filters,['year'=>$year->id,'period'=>$period->id]);
        @endphp
        <div class="toolbar context">
            <strong>{{ $year->year }} · {{ $period->name }}</strong>
            <span class="badge {{ $complete ? 'green' : 'amber' }}">{{ $complete ? 'Período cerrado · cobertura completa' : 'Resultados parciales' }}</span>
        </div>
        <div class="overview">
            @foreach([
                ['Matrículas del filtro',$summary['counts']->enrolled,$summary['counts']->active.' activas · '.$summary['counts']->retired.' retiradas'],
                ['Grupos',$summary['totals']->groups,$summary['totals']->teachers.' docentes activos en el alcance'],
                ['Promedio del período',$marks->average === null ? '—' : number_format($marks->average,2),$marks->recorded.' calificaciones registradas'],
                ['Aprobación',$passing === null ? '—' : $passing.' %',$summary['minimum'] === null ? 'Mínimo institucional sin configurar' : $marks->approved.' aprobadas de '.$marks->recorded],
                ['Cobertura de notas',$coverage === null ? '—' : $coverage.' %',$marks->recorded.' de '.$marks->expected.' esperadas'],
                ['Estudiantes en seguimiento',$followupCount,'Con alertas vigentes por revisar o atender'],
            ] as [$label,$value,$detail])
                <div class="card metric"><span>{{ $label }}</span><strong>{{ $value }}</strong><small>{{ $detail }}</small></div>
            @endforeach
        </div>

        <div class="statistics-grid listing">
            <section class="card editor">
                <h2>Desempeño</h2>
                @if($marks->recorded)
                    <div class="statistics-stack" aria-hidden="true">
                        @foreach($summary['distribution'] as $label=>$count)<span class="statistics-band {{ ['red','amber','green','blue'][$loop->index] }}" style="flex-grow:{{ $count }}"></span>@endforeach
                    </div>
                @endif
                <ul class="statistics-legend">@foreach($summary['distribution'] as $label=>$count)<li><strong>{{ $label }}</strong> {{ $count }}</li>@endforeach</ul>
                <p><small>Solo notas registradas. Se usa la escala del año o la escala general del portal.</small></p>
            </section>
            <section class="card editor">
                <h2>Evolución por período</h2>
                @php $points = $summary['trend']->keyBy('number'); @endphp
                <svg class="statistics-line" viewBox="0 0 340 105" aria-hidden="true">
                    <path d="M25 14V84H320 M25 49H320 M25 14H320" fill="none" stroke="#d4dfef"/>
                    @foreach($points as $number=>$point)
                        @if($point->average !== null)
                            @php
                                $x = 30 + ($number - 1) * 94;
                                $y = 84 - ($point->average - 1) * 17.5;
                                $prior = $points->get($number - 1);
                            @endphp
                            @if($prior?->average !== null)<line x1="{{ $x-94 }}" y1="{{ 84-($prior->average-1)*17.5 }}" x2="{{ $x }}" y2="{{ $y }}" stroke="#2168b3" stroke-width="3"/>@endif
                            <circle cx="{{ $x }}" cy="{{ $y }}" r="4" fill="#2168b3"/>
                        @endif
                    @endforeach
                </svg>
                <ul class="statistics-legend">@foreach($summary['trend'] as $row)<li>P{{ $row->number }} <strong>{{ $row->average === null ? '—' : number_format($row->average,2) }}</strong><small>{{ $row->recorded }}/{{ $row->expected }}</small></li>@endforeach</ul>
                @if($summary['variation']?->pairs)
                    <p>Variación frente al período previo <strong>{{ sprintf('%+.2f', $summary['variation']->delta) }}</strong> · {{ $summary['variation']->pairs }} pares comparables</p>
                @endif
                <p><small>Los promedios pueden tener coberturas distintas. La alerta de descenso compara únicamente asignaturas con nota en ambos períodos.</small></p>
            </section>
        </div>

        <section class="card editor listing">
            <h2>Asistencia del período</h2>
            <ul class="statistics-legend">
                @forelse($summary['attendance'] as $attendance)
                    <li><strong>{{ $attendance->unit }}</strong> {{ $attendance->percentage === null ? 'Incompleta' : $attendance->percentage.' %' }}
                        <small>{{ $attendance->recorded }}/{{ $attendance->expected }} marcas · {{ $attendance->absences }} fallas registradas</small></li>
                @empty<li>No hay registros en el alcance.</li>@endforelse
            </ul>
            @if($summary['absenceSource'] === 'manual')
                <p>Fallas manuales en notas registradas: {{ $marks->manual_absences ?? '—' }}.</p>
            @endif
            <p><small>Jornadas y clases se cuentan por separado. El porcentaje requiere que estén registradas todas las marcas de las sesiones abiertas.</small></p>
        </section>

        <div class="statistics-grid listing">
            <section class="card editor">
                <h2>Comparación de grupos</h2>
                @php
                    $ranked = $summary['groups']->whereNotNull('average');
                    $highest = $ranked->first();
                    $lowest = $ranked->last();
                @endphp
                @if($highest)
                    <p><small>Mayor promedio {{ $highest->label }} ({{ number_format($highest->average,2) }}) · Menor {{ $lowest->label }} ({{ number_format($lowest->average,2) }}).</small></p>
                @endif
                @include('ie.statistics-bars',['groups'=>$ranked->take(6),'comparison'=>'average'])
            </section>
            <section class="card editor">
                <h2>Asignaturas con más resultados insuficientes</h2>
                @if($summary['minimum'] === null)<p>Configura la nota mínima del año para calcular esta comparación.</p>
                @else
                    @include('ie.statistics-bars',['groups'=>$summary['subjects']->where('recorded','>',0)->take(6),'comparison'=>'failed'])
                @endif
            </section>
        </div>

        @foreach(['groups'=>'Resultados por grupo','subjects'=>'Resultados por asignatura','levels'=>'Resultados por grado'] as $key=>$label)
            @php
                $ordered = match($filters['sort'] ?? 'average') {
                    'name' => $summary[$key]->sortBy('label',SORT_NATURAL),
                    'coverage' => $summary[$key]->sortByDesc(fn($row)=>AcademicStatistics::ratio($row->recorded,$row->expected) ?? -1),
                    default => $summary[$key]->sortByDesc(fn($row)=>$row->average ?? -1),
                };
            @endphp
            <details class="card editor listing statistics-details" @if($key === 'subjects') open @endif>
                <summary>{{ $label }}</summary>
                <div class="scroll-table"><table>
                    <thead><tr><th>Segmento</th><th>Promedio</th><th>Aprobación</th><th>Cobertura</th></tr></thead>
                    <tbody>@forelse($ordered as $row)
                        <tr><th scope="row">{{ $row->label }}</th><td>{{ $row->average === null ? '—' : number_format($row->average,2) }}</td>
                            <td>{{ !$row->recorded || $summary['minimum'] === null ? '—' : AcademicStatistics::ratio($row->approved,$row->recorded).' %' }}</td>
                            <td>{{ $row->recorded }}/{{ $row->expected }}</td></tr>
                    @empty<tr><td colspan="4">Sin notas esperadas para esta selección.</td></tr>@endforelse</tbody>
                </table></div>
            </details>
        @endforeach

        @if($admin)
            <section class="card editor listing"><h2>Promoción consolidada</h2>
                @if($summary['promotion'])
                    <p>Tasa de promoción {{ $summary['promotion']['rate'] === null ? '—' : $summary['promotion']['rate'].' %' }} · {{ $summary['promotion']['eligible'] }} decisiones elegibles</p>
                    <p>Promedio definitivo {{ $summary['promotion']['annual']->average === null ? '—' : number_format($summary['promotion']['annual']->average,2) }}
                        · Aprobación definitiva {{ $summary['promotion']['approval'] === null ? '—' : $summary['promotion']['approval'].' %' }}</p>
                    <ul class="statistics-legend">@foreach($summary['promotion']['outcomes'] as $code=>$count)<li>{{ AnnualResults::OUTCOMES[$code] }} <strong>{{ $count }}</strong></li>@endforeach</ul>
                @else <p>El año seleccionado todavía no tiene un cierre consolidado vigente.</p>@endif
            </section>
            @if($year->allowsEditing())
                <details class="card editor listing statistics-details"><summary>Configurar reglas de seguimiento</summary>
                    <form class="editor-form" method="post" action="{{ route('statistics.configure',$year) }}">@csrf
                        <input type="hidden" name="low_scores" value="0">
                        <label class="annual-confirm"><input type="checkbox" name="low_scores" value="1" @checked($settings?->low_scores)> Alertar por notas inferiores al mínimo institucional</label>
                        <div class="annual-inputs">
                            <label>Evaluaciones pendientes<input name="pending_threshold" type="number" min="1" max="100" value="{{ $settings?->pending_threshold }}"></label>
                            <label>Asignaturas no aprobadas<input name="failed_threshold" type="number" min="1" max="100" value="{{ $settings?->failed_threshold }}"></label>
                            <label>Descenso mínimo en puntos<input name="decline_threshold" type="number" min="0.1" max="4" step="0.1" value="{{ $settings?->decline_threshold }}"></label>
                            <label>Fallas de asistencia recurrente<input name="absence_threshold" type="number" min="1" max="1000" value="{{ $settings?->absence_threshold }}"></label>
                        </div><p><small>Deja un umbral vacío para desactivar la regla correspondiente.</small></p>
                        <div><button class="primary">Guardar reglas</button></div>
                    </form>
                </details>
            @endif
        @endif
        @isset($teacherStudents)
            <section class="card editor listing">
                <h2>Estudiantes con notas pendientes o insuficientes</h2>
                <div class="scroll-table"><table>
                    <thead><tr><th>Estudiante</th><th>Grupo</th><th>Notas pendientes</th><th>Notas insuficientes</th></tr></thead>
                    <tbody>@forelse($teacherStudents as $row)
                        <tr><th scope="row">{{ $row->last_name }}, {{ $row->first_name }}</th><td>{{ $row->code }}</td>
                            <td>{{ $row->expected - $row->recorded }}</td><td>{{ $summary['minimum'] === null ? '—' : $row->recorded - $row->approved }}</td></tr>
                    @empty<tr><td colspan="4">Sin notas pendientes o insuficientes en las asignaciones del filtro.</td></tr>@endforelse</tbody>
                </table></div>
                @if($teacherStudents->hasPages())<div class="pagination">{{ $teacherStudents->links() }}</div>@endif
            </section>
        @endisset
        <section class="card editor listing">
            <h2>Seguimiento preventivo</h2>
            <div class="scroll-table"><table>
                <thead><tr><th>Estudiante</th><th>Grupo</th><th>Condición</th><th>Estado y observación</th></tr></thead>
                <tbody>@forelse($summary['alerts'] as $alert)
                    <tr><th scope="row">{{ $alert->last_name }}, {{ $alert->first_name }}</th><td>{{ $alert->code }}</td>
                        <td>{{ AcademicStatistics::RULES[$alert->rule] }}<small class="statistics-small">
                            @if($alert->rule === 'low') {{ $alert->observed }} nota(s) por debajo de {{ $alert->threshold }}
                            @else {{ $alert->observed }} · umbral {{ $alert->threshold }}@endif
                        </small></td>
                        <td><details><summary>{{ AcademicStatistics::STATUSES[$alert->status ?? 'pending'] }}</summary>
                            @if($alert->responsible_name)<p><small>{{ $alert->responsible_name }}</small></p>@endif
                            <form class="editor-form" method="post" action="{{ route('statistics.follow',[$alert->enrollment_id,$alert->rule,...$params]) }}">@csrf
                                <label>Estado<select name="followup_status">@foreach(AcademicStatistics::STATUSES as $code=>$text)<option value="{{ $code }}" @selected(($alert->status ?? 'pending') === $code)>{{ $text }}</option>@endforeach</select></label>
                                <label>Observación<textarea name="observation" maxlength="1000" rows="2">{{ $alert->observation }}</textarea></label>
                                <div><button class="soft">Guardar seguimiento</button></div>
                            </form></details></td></tr>
                @empty<tr><td colspan="4">No hay alertas para las reglas y filtros seleccionados.</td></tr>@endforelse</tbody>
            </table></div>
            @if($summary['alerts']->hasPages())<div class="pagination">{{ $summary['alerts']->links() }}</div>@endif
        </section>
        <details class="card editor listing statistics-details"><summary>Exportar reporte filtrado</summary>
            <ul class="annual-checks">@foreach($reports as $key=>$label)
                @php $export = array_replace($params,['report'=>$key]); @endphp
                <li>{{ $label }} · <a class="audit-score-link" href="{{ route('statistics.export',['csv',...$export]) }}">CSV</a> · <a class="audit-score-link" href="{{ route('statistics.export',['pdf',...$export]) }}">PDF</a></li>
            @endforeach</ul>
            <p><small>El reporte de seguimiento incluye nombres. Los reportes agregados solo muestran indicadores.</small></p>
        </details>
    @endunless
</x-ie-layout>
