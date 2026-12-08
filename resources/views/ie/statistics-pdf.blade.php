<!doctype html><html lang="es"><head><meta charset="utf-8"><title>{{ $heading }}</title>
<style>body{font:10px 'DejaVu Sans',sans-serif;color:#162840} th,td{border:1px solid #cdd9e8;padding:6px;text-align:left} table{width:100%;border-collapse:collapse} th{background:#edf4fc} thead{display:table-header-group} tr{page-break-inside:avoid}</style>
</head><body>
<h1>{{ config('school.institution') }} · {{ $heading }}</h1>
<p>{{ $year->year }} · {{ $period->name }} · Matrículas {{ ['active'=>'activas','retired'=>'retiradas','all'=>'de todos los estados'][$filters['status'] ?? 'all'] }}</p>
@foreach(['grade'=>'Grado','group'=>'Grupo','subject'=>'Asignatura','area'=>'Área','teacher'=>'Docente'] as $filter=>$label)
    @isset($filters[$filter])<p>{{ $label }} · {{ $filters[$filter] }}</p>@endisset
@endforeach
@if($limited)<p>Se muestran las primeras 250 alertas. El CSV contiene todos los registros del filtro.</p>@endif
<table><thead><tr>@foreach($headers as $header)<th>{{ $header }}</th>@endforeach</tr></thead>
<tbody>@forelse($rows as $row)<tr>@foreach($row as $value)<td>{{ $value ?? '—' }}</td>@endforeach</tr>
@empty<tr><td colspan="{{ count($headers) }}">Sin registros para el filtro.</td></tr>@endforelse</tbody></table>
</body></html>
