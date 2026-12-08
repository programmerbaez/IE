<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Reporte de asistencia</title>
<style>
    body { font: 9px 'DejaVu Sans', sans-serif; color: #172033; }
    h1 { color: #17457d; font-size: 18px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #ccd5df; padding: 5px; text-align: left; }
    thead { display: table-header-group; background: #eaf1fa; }
</style>
</head>
<body>
<h1>{{ config('school.institution') }} · Asistencia</h1>
<p>Grupo {{ $group->code }} · {{ $group->academicYear->year }} · {{ $period?->name ?? 'Consolidado anual' }} {{ $filters['day'] ?? '' }}</p>
@include('ie.attendance-report-table')
</body>
</html>
