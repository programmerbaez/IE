@use('App\Services\Timetable')
<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Horario escolar</title>
<style>body{font:10px 'DejaVu Sans',sans-serif;color:#152840} h1{font-size:18px} table{width:100%;border-collapse:collapse} th,td{padding:6px;border:1px solid #d1dae4;text-align:left} th{background:#eef4fa} thead{display:table-header-group} tr{page-break-inside:avoid}</style>
</head><body>
<h1>{{ config('school.institution') }} · {{ $version->name }}</h1>
<p>{{ $year->year }} · {{ $version->starts_on }} a {{ $version->ends_override ?? $version->ends_on }} · {{ ['draft'=>'Borrador','published'=>'Publicado','archived'=>'Archivado'][$version->state] }}</p>
<table><thead><tr><th>Día</th><th>Horario</th><th>Grupo</th><th>Asignatura</th><th>Docente</th><th>Aula</th></tr></thead>
<tbody>@foreach($visible->sortBy(['weekday','starts']) as $entry)
    @php $class = $plan['assignments']->get($entry->assignment_id); @endphp
    <tr><td>{{ Timetable::DAYS[$entry->weekday] }}</td><td>{{ Timetable::clock($entry->starts) }}–{{ Timetable::clock($entry->ends) }}</td>
        <td>{{ $class?->code }}</td><td>{{ $class?->subject }}</td><td>{{ $labels->get($entry->teacher_id) }}</td><td>{{ $plan['rooms']->get($entry->school_room_id)?->name ?? '—' }}</td></tr>
@endforeach</tbody></table>
@if($exceptions->isNotEmpty())
<h2>Excepciones por fecha</h2>
@foreach($exceptions as $exception)
    <p>{{ $exception->day }} · {{ Timetable::clock($exception->starts) }} · {{ $exception->subject }} · {{ $exception->cancelled ? 'Cancelada' : 'Sustituye '.$labels->get($exception->teacher_id) }}</p>
@endforeach
@endif
</body></html>
