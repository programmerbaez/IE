<x-ie-layout :title="'Reportes de asistencia · '.$group->code">
    <x-slot:actions>
        <div class="toolbar">
            <a class="soft" href="{{ route('attendance.group', $group) }}">Planillas</a>
            <a class="soft" href="{{ route('attendance.pdf', [$group, ...$filters]) }}">PDF</a>
            <a class="soft" href="{{ route('attendance.csv', [$group, ...$filters]) }}">CSV</a>
        </div>
    </x-slot:actions>
    <form method="get" action="{{ route('attendance.report', $group) }}" class="card audit-filters editor-form">
        <label>Período
            <select name="period_id">
                <option value="">Todo el año</option>
                @foreach($periods as $option)<option value="{{ $option->id }}" @selected(($filters['period_id'] ?? null) == $option->id)>{{ $option->name }}</option>@endforeach
            </select>
        </label>
        <label>Fecha <input type="date" name="day" value="{{ $filters['day'] ?? '' }}"></label>
        <label>Estudiante
            <select name="enrollment_id">
                <option value="">Todo el grupo</option>
                @foreach($students as $student)
                    <option value="{{ $student->enrollment_id }}" @selected(($filters['enrollment_id'] ?? null) == $student->enrollment_id)>{{ $student->last_name }}, {{ $student->first_name }}</option>
                @endforeach
            </select>
        </label>
        <label class="annual-confirm"><input type="checkbox" name="recurrent" value="1" @checked(!empty($filters['recurrent']))> Solo ausentismo recurrente del período</label>
        <div class="toolbar audit-filter-actions"><button class="primary">Consultar</button><a class="soft" href="{{ route('attendance.report', $group) }}">Limpiar</a></div>
    </form>
    <p class="context"><small>El porcentaje usa las sesiones programadas en la aplicación. Las jornadas y las clases se muestran por separado. Las alertas se calculan para un período completo de registro.</small></p>
    <section class="card scroll-table">@include('ie.attendance-report-table')</section>
    @if($detail)
        <section class="card scroll-table listing">
            <table>
                <thead><tr><th>Estudiante</th><th>Fecha</th><th>Modalidad o asignatura</th><th>Bloque</th><th>Estado</th></tr></thead>
                <tbody>@forelse($detail as $row)
                    <tr><th scope="row">{{ $row->last_name }}, {{ $row->first_name }}</th><td>{{ $row->day }}</td>
                        <td>{{ $row->subject_name ?? 'Jornada escolar' }}</td><td>{{ $row->slot }}</td>
                        <td>{{ \App\Services\AttendanceRegister::STATES[$row->effective] }}</td></tr>
                @empty<tr><td colspan="5">No hay registros individuales para esta consulta.</td></tr>@endforelse</tbody>
            </table>
            @if($detail->hasPages())<div class="pagination">{{ $detail->links() }}</div>@endif
        </section>
    @endif
</x-ie-layout>
