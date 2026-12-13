<div class="toolbar report-bar">
    <span class="badge muted">Solo lectura</span>
    <small>Promedio anual no ponderado: suma de las cuatro notas ÷ 4. Si falta alguna nota, el promedio queda pendiente.</small>
</div>
<section class="card scroll-table">
    <table class="sheet-table">
        <thead><tr>
            <th>Estudiante</th>
            @if($showSubject)<th>Materia</th>@endif
            <th>P1</th><th>P2</th><th>P3</th><th>P4</th><th>Suma</th><th>Promedio anual</th>
        </tr></thead>
        <tbody>
            @forelse($annualRows as $row)
                <tr>
                    <th scope="row">{{ $row['student'] }}</th>
                    @if($showSubject)<td>{{ $row['subject'] }}</td>@endif
                    @for($number = 1; $number <= 4; $number++)
                        <td>{{ $row['scores'][$number] === null ? '—' : number_format($row['scores'][$number], 1) }}</td>
                    @endfor
                    <td>{{ $row['sum'] === null ? '—' : number_format($row['sum'], 1) }}</td>
                    <td>
                        @if($row['average'] === null)
                            <span class="badge muted">Pendiente</span>
                        @else
                            <strong>{{ rtrim(rtrim(number_format($row['average'], 3), '0'), '.') }}</strong>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="{{ $showSubject ? 8 : 7 }}">No hay estudiantes con materias asignadas en este grupo.</td></tr>
            @endforelse
        </tbody>
    </table>
</section>
