<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Boletines académicos</title>
<style>
    @page { margin: 35px 36px; }
    body { font: 10px 'DejaVu Sans', sans-serif; color: #172033; }
    .page { page-break-after: always; }
    header { border-bottom: 2px solid #17457d; margin-bottom: 16px; padding-bottom: 8px; }
    h1 { color: #17457d; font-size: 21px; margin: 0; }
    h2 { font-size: 13px; margin-bottom: 8px; }
    p { margin: 5px 0; }
    table { border-collapse: collapse; width: 100%; }
    th, td { border: 1px solid #ccd5df; padding: 5px 4px; vertical-align: top; }
    th { background: #eaf1fa; text-align: left; }
    thead { display: table-header-group; }
    .center { text-align: center; }
    .detail { margin-bottom: 12px; }
    .detail td { width: 50%; }
    .summary { margin-top: 12px; }
    .observation { border: 1px solid #ccd5df; padding: 8px; min-height: 28px; }
    .signatures { margin-top: 45px; page-break-inside: avoid; }
    .signatures td { border: 0; width: 50%; padding-right: 35px; text-align: center; }
    .signatures div { border-top: 1px solid #253347; padding-top: 4px; }
</style>
</head>
<body>
@foreach($reports as $report)
    @php
        $student = $report['enrollment']->student;
        $final = $period->number === 4 ? $annual->get($report['enrollment']->id) : null;
        $snapshot = $annual->get($report['enrollment']->id)['snapshot'] ?? null;
    @endphp
    <section class="{{ $loop->last ? '' : 'page' }}">
        <header><h1>{{ config('school.institution') }}</h1><p>Boletín académico · {{ $group->academicYear->year }} · {{ $period->name }}</p></header>
        <table class="detail"><tbody>
            <tr><td><strong>Estudiante</strong> {{ $snapshot['student_full_name'] ?? ($student->first_name.' '.$student->last_name) }}</td>@unless($familyCopy ?? false)<td><strong>Documento</strong> {{ $student->document_type }} {{ $student->document_number }}</td>@endunless</tr>
            <tr><td><strong>Grado y grupo</strong> {{ $gradeName }} · {{ $group->code }}</td><td><strong>Director de curso</strong> {{ $group->directorTeacher?->display_name ?? 'Sin asignar' }}</td></tr>
        </tbody></table>
        <table><thead><tr>
            <th>Materia</th><th>Horas/sem.</th>
            @foreach($periods as $item)<th class="center">P{{ $item->number }}</th>@endforeach
            <th>Nota actual</th><th>Desempeño</th><th>{{ $absenceSource === 'class' ? 'Fallas (clases)' : 'Fallas' }}</th>@if($final)<th>Definitiva</th>@endif
        </tr></thead><tbody>
            @foreach($subjects as $subject)
                @php $current = $report['scores']->get($subject->subject_id)?->get($period->id); @endphp
                <tr>
                    <td>{{ $subject->subject_name }}</td><td class="center">{{ $subject->weekly_hours ?? '—' }}</td>
                    @foreach($periods as $item)
                        @php $historic = $report['scores']->get($subject->subject_id)?->get($item->id); @endphp
                        <td class="center">{{ $historic ? number_format($historic->numeric_score, 1) : '—' }}</td>
                    @endforeach
                    <td class="center">{{ $current ? number_format($current->numeric_score, 1) : '—' }}</td>
                    <td>{{ $current ? \App\Services\Performance::label($current->numeric_score, $policy['scale'] ?? null) : '—' }}</td>
                    <td class="center">{{ $report['absence_by_subject'][$subject->subject_id] ?? '—' }}</td>
                    @if($final)<td class="center">{{ $final['snapshot']['subjects'][$subject->subject_id]['final'] ?? '—' }}</td>@endif
                </tr>
            @endforeach
        </tbody></table>
        <p class="summary"><strong>Promedio general</strong> {{ $report['average'] === null ? 'Pendiente' : number_format($report['average'], 1) }}{{ !$report['complete'] && $report['average'] !== null ? ' (parcial)' : '' }}
            @unless($familyCopy ?? false)&nbsp;&nbsp; <strong>Puesto en el grupo</strong> {{ $report['rank'] ?? 'Pendiente' }}@endunless</p>
        @if($final)
            <p><strong>Promedio general anual</strong> {{ $final['snapshot']['average'] ?? '—' }}
                &nbsp;&nbsp; <strong>Resultado</strong> {{ \App\Services\AnnualResults::OUTCOMES[$final['outcome']] }}</p>
        @endif
        @if($absenceSource === 'daily')
            <p><strong>Fallas por jornada</strong> {{ $report['daily_absences'] ?? 'Pendiente de registro' }}</p>
        @elseif($absenceSource === 'class')
            <p>Fuente de fallas: asistencia por clase. Un guion indica un registro incompleto o sin sesiones.</p>
        @endif
        <p><strong>Convivencia</strong> {{ $report['directorNote'] ? number_format($report['directorNote']->behavior_score, 1) : 'Pendiente' }}</p>
        @unless($familyCopy ?? false)
        <h2>Observación del director de curso</h2>
        <div class="observation">{!! nl2br(e($report['directorNote']?->general_observation ?? 'Sin observación registrada.')) !!}</div>
        @endunless
        <table class="signatures"><tr><td><div>Rector</div></td><td><div>Director de Curso</div></td></tr></table>
    </section>
@endforeach
</body>
</html>
