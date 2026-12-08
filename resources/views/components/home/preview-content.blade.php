@if($example === 'resumen')
    <p class="home-demo-label">Año lectivo · Período 2</p>
    <h2>Resumen académico</h2>
    <div class="home-demo-metrics">
        <div><span>Cobertura de notas</span><strong>84 %</strong></div>
        <div><span>Promedio del período</span><strong>4,1</strong></div>
    </div>
    <div class="home-demo-chart">
        <h3>Evolución por período</h3>
        <svg viewBox="0 0 280 78" aria-hidden="true" preserveAspectRatio="none">
            <path d="M10 19H270 M10 43H270 M10 69H270" class="home-chart-guide"/>
            <path d="M23 60 L100 42 L179 48 L256 21" class="home-chart-series"/>
            <g class="home-chart-dot"><circle cx="23" cy="60" r="4"/><circle cx="100" cy="42" r="4"/><circle cx="179" cy="48" r="4"/><circle cx="256" cy="21" r="4"/></g>
        </svg>
        <ul class="home-chart-labels"><li>P1 <strong>3,6</strong></li><li>P2 <strong>4,1</strong></li><li>P3 <strong>3,9</strong></li><li>P4 <strong>4,5</strong></li></ul>
    </div>
@elseif($example === 'horario')
    <p class="home-demo-label">Grupo de ejemplo</p><h2>Horario semanal</h2>
    <table class="home-demo-table"><thead><tr><th scope="col">Día</th><th scope="col">Clase</th><th scope="col">Hora</th></tr></thead><tbody>
        <tr><td>Lunes</td><td>Matemáticas</td><td>08:00</td></tr>
        <tr><td>Martes</td><td>Ciencias</td><td>09:00</td></tr>
        <tr><td>Miércoles</td><td>Lengua</td><td>08:00</td></tr>
        <tr><td>Jueves</td><td>Inglés</td><td>10:00</td></tr>
    </tbody></table>
@elseif($example === 'asistencia')
    <p class="home-demo-label">Matemáticas · Jornada de ejemplo</p><h2>Asistencia de clase</h2>
    <table class="home-demo-table"><thead><tr><th scope="col">Estudiante</th><th scope="col">Estado</th></tr></thead><tbody>
        <tr><td>Estudiante A</td><td><span class="home-tag good">Presente</span></td></tr>
        <tr><td>Estudiante B</td><td><span class="home-tag caution">Llegada tarde</span></td></tr>
        <tr><td>Estudiante C</td><td><span class="home-tag">Pendiente</span></td></tr>
    </tbody></table>
@elseif($example === 'notas')
    <p class="home-demo-label">Período 2 · Matemáticas</p><h2>Planilla de calificaciones</h2>
    <table class="home-demo-table"><thead><tr><th scope="col">Estudiante</th><th scope="col">Nota</th><th scope="col">Desempeño</th></tr></thead><tbody>
        <tr><td>Estudiante A</td><td>4,8</td><td>Superior</td></tr>
        <tr><td>Estudiante B</td><td>4,2</td><td>Alto</td></tr>
        <tr><td>Estudiante C</td><td>3,5</td><td>Básico</td></tr>
    </tbody></table>
@else
    <p class="home-demo-label">Grado décimo · Cierre anual</p><h2>Resultados definitivos</h2>
    <table class="home-demo-table"><thead><tr><th scope="col">Estudiante</th><th scope="col">Promedio</th><th scope="col">Resultado</th></tr></thead><tbody>
        <tr><td>Estudiante A</td><td>4,6</td><td>Promovido</td></tr>
        <tr><td>Estudiante B</td><td>4,0</td><td>Por confirmar</td></tr>
        <tr><td>Estudiante C</td><td>—</td><td>Pendiente</td></tr>
    </tbody></table>
@endif
