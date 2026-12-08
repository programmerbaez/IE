<table>
    <thead><tr><th>Estudiante</th><th>Unidad</th><th>Modalidad o materia</th><th>Programadas</th><th>Registradas</th><th>Pendientes</th>
        <th>Fallas</th><th>Fallas oficiales de la matrícula</th><th>Justificadas</th><th>Sin justificar</th><th>Tardes</th><th>Asistencia</th><th>Alerta</th></tr></thead>
    <tbody>@forelse($items as $item)
        <tr><th scope="row">{{ $item['student'] }}</th><td>{{ $item['unit'] }}</td><td>{{ $item['label'] }}</td>
            <td>{{ $item['total'] }}</td><td>{{ $item['registered'] }}</td><td>{{ $item['pending'] }}</td>
            <td>{{ $item['complete'] ? $item['absences'] : '—' }}</td><td>{{ $item['official'] ?? '—' }}</td>
            <td>{{ $item['excused'] }}</td><td>{{ $item['absent'] }}</td><td>{{ $item['late'] }}</td>
            <td>{{ $item['percentage'] === null ? '—' : $item['percentage'].' %' }}</td>
            <td>{{ $item['alert'] ? 'Recurrente' : '—' }}</td></tr>
    @empty<tr><td colspan="13">No hay registros para los filtros seleccionados.</td></tr>@endforelse</tbody>
</table>
