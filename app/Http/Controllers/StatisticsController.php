<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Services\AcademicStatistics;
use App\Services\AnnualResults;
use App\Services\AuditOperation;
use App\Services\SpreadsheetCsv;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StatisticsController extends Controller
{
    private const REPORTS = ['overview' => 'Consolidado institucional', 'grades' => 'Resultados por grado', 'groups' => 'Resultados por grupo',
        'subjects' => 'Resultados por asignatura', 'attendance' => 'Asistencia', 'promotion' => 'Promoción consolidada', 'followups' => 'Seguimiento'];

    public function __construct(private readonly AcademicStatistics $statistics) {}

    private function context(Request $request): array
    {
        $filters = $request->validate([
            'year' => 'nullable|integer|min:1', 'period' => 'nullable|integer|min:1', 'grade' => 'nullable|integer|min:1',
            'group' => 'nullable|integer|min:1', 'subject' => 'nullable|integer|min:1', 'area' => 'nullable|string|max:100',
            'teacher' => 'nullable|integer|min:1', 'status' => ['nullable', Rule::in(['all', 'active', 'retired'])],
            'sort' => ['nullable', Rule::in(['average', 'coverage', 'name'])],
            'report' => ['nullable', Rule::in(array_keys(self::REPORTS))],
        ]);
        $filters = array_filter($filters, fn ($value) => $value !== null && $value !== '');
        $user = $request->user();
        $admin = $user->role === 'admin';
        if (! $admin && isset($filters['teacher'])) {
            abort_unless((int) $filters['teacher'] === $user->teacher?->id, 403);
        }
        $years = AcademicYear::orderByDesc('year')->get();
        $year = isset($filters['year']) ? $years->findOrFail((int) $filters['year']) : ($years->firstWhere('is_current', 1) ?? $years->first());
        $periods = $year?->periods()->orderBy('number')->get() ?? collect();
        $period = isset($filters['period']) ? $periods->firstWhere('id', (int) $filters['period']) : ($periods->firstWhere('is_active', 1) ?? $periods->last());
        abort_if(isset($filters['period']) && ! $period, 404);
        $options = collect();
        if ($year) {
            $catalogue = $this->statistics->catalogue($year, $user);
            $options = (clone $catalogue)->leftJoin('teachers as t', 't.id', '=', 'assignment.teacher_id')->leftJoin('users as u', 'u.id', '=', 't.user_id')
                ->distinct()->get(['g.id as group', 'g.code', 'g.grade_id as grade', 'grade.name as grade_name', 'plan.subject_id as subject',
                    'plan.subject_name', 'plan.area_name as area', 'assignment.teacher_id as teacher', 'u.name as teacher_name']);
            if (! $admin) {
                foreach (['group', 'grade', 'subject', 'area'] as $dimension) {
                    abort_if(isset($filters[$dimension]) && ! $options->contains($dimension, $filters[$dimension]), 403);
                }
            }
        }

        return compact('filters', 'user', 'admin', 'years', 'year', 'periods', 'period', 'options');
    }

    public function index(Request $request)
    {
        $data = $this->context($request);
        $data['reports'] = array_filter(self::REPORTS, fn ($key) => $data['admin'] || $key !== 'promotion', ARRAY_FILTER_USE_KEY);
        if (! $data['admin']) {
            $data['reports']['overview'] = 'Consolidado de asignaciones';
        }
        if ($data['year'] && $data['period']) {
            $summary = $this->statistics->summary($data['year'], $data['period'], $data['user'], $data['filters']);
            $followupCount = DB::query()->fromSub(clone $summary['alerts'], 'visible_alerts')->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'resolved'))->distinct()->count('enrollment_id');
            $summary['alerts'] = $summary['alerts']->orderBy('student.last_name')->orderBy('student.first_name')->orderBy('alert.rule')->paginate(25)->withQueryString();
            $settings = DB::table('academic_alert_settings')->where('academic_year_id', $data['year']->id)->first();
            $data += compact('summary', 'settings', 'followupCount');
            if (! $data['admin']) {
                $data['teacherStudents'] = $this->statistics->teacherStudents($data['year'], $data['period'], $data['user'], $data['filters'])
                    ->paginate(25, pageName: 'student_page')->withQueryString();
            }
        }

        return view('ie.statistics', $data);
    }

    public function configure(Request $request, AcademicYear $year)
    {
        $settings = $request->validate([
            'low_scores' => 'required|boolean', 'pending_threshold' => 'nullable|integer|between:1,100',
            'failed_threshold' => 'nullable|integer|between:1,100', 'decline_threshold' => 'nullable|numeric|decimal:0,1|between:0.1,4',
            'absence_threshold' => 'nullable|integer|between:1,1000',
        ]);
        foreach (['pending_threshold', 'failed_threshold', 'decline_threshold', 'absence_threshold'] as $key) {
            $settings[$key] ??= null;
        }
        AuditOperation::run($request->user(), null, 1, function () use ($year, $settings): void {
            abort_unless($year->fresh()?->allowsEditing(), 403);
            $query = DB::table('academic_alert_settings');
            $before = $query->where('academic_year_id', $year->id)->first();
            DB::table('academic_alert_settings')->updateOrInsert(['academic_year_id' => $year->id], $settings);
            AuditOperation::record('academic_alert_settings', $year->id, 'update', $before ? (array) $before : null, $settings, $year);
        });

        return back()->with('status', 'Reglas de seguimiento guardadas.');
    }

    public function follow(Request $request, int $enrollment, string $rule)
    {
        $data = $this->context($request);
        abort_unless($data['period'] && isset(AcademicStatistics::RULES[$rule]), 404);
        $update = $request->validate(['followup_status' => ['required', Rule::in(array_keys(AcademicStatistics::STATUSES))], 'observation' => 'nullable|string|max:1000']);
        $state = $update['followup_status'];
        $note = $update['observation'] ?? null;
        AuditOperation::run($data['user'], null, 1, function () use ($data, $enrollment, $rule, $state, $note): void {
            $year = $data['year'];
            $period = $data['period'];
            $user = $data['user'];
            $found = $this->statistics->alerts($year, $period, $user, $data['filters'])->where('alert.enrollment_id', $enrollment)->where('alert.rule', $rule)->first();
            abort_unless($found, 404);
            $key = ['period_id' => $period->id, 'enrollment_id' => $enrollment, 'scope' => $this->statistics->scope($user, $data['filters']), 'rule' => $rule];
            $before = DB::table('academic_followups')->where($key)->first();
            if ($before && $before->status === $state && $before->observation === $note) {
                return;
            }
            $values = ['status' => $state, 'observation' => $note, 'responsible_id' => $user->id, 'responsible_name' => $user->name, 'updated_at' => now()];
            DB::table('academic_followups')->updateOrInsert($key, $values);
            $id = DB::table('academic_followups')->where($key)->value('id');
            AuditOperation::record('academic_followups', $id, 'update', $before ? ['status' => $before->status] : null,
                ['status' => $state, 'rule' => $rule], $year, period: $period);
        });

        return back()->with('status', 'Seguimiento guardado.');
    }

    public function export(Request $request, string $format)
    {
        $data = $this->context($request);
        abort_unless($data['year'] && $data['period'], 404);
        $kind = $data['filters']['report'] ?? 'overview';
        abort_if($kind === 'promotion' && ! $data['admin'], 403);
        $summary = $this->statistics->summary($data['year'], $data['period'], $data['user'], $data['filters']);
        [$headers,$rows] = $this->report($kind, $summary);
        $filename = "estadisticas-{$data['year']->year}-{$kind}";
        if ($format === 'csv') {
            return SpreadsheetCsv::download($filename.'.csv', function ($output) use ($headers, $rows): void {
                SpreadsheetCsv::row($output, $headers);
                foreach ($rows as $row) {
                    SpreadsheetCsv::row($output, $row);
                }
            });
        }
        $limited = $kind === 'followups' && (clone $summary['alerts'])->count() > 250;
        if ($kind === 'followups') {
            $rows = collect($rows)->take(250);
        }

        return Pdf::loadView('ie.statistics-pdf', $data + ['headers' => $headers, 'rows' => $rows, 'heading' => ! $data['admin'] && $kind === 'overview' ? 'Consolidado de asignaciones' : self::REPORTS[$kind], 'limited' => $limited])
            ->setPaper('letter', 'landscape')->download($filename.'.pdf');
    }

    private function report(string $kind, array $stats): array
    {
        if (in_array($kind, ['grades', 'groups', 'subjects'], true)) {
            return [['Segmento', 'Notas esperadas', 'Notas registradas', 'Promedio', 'Aprobación (%)', 'Cobertura (%)'],
                $stats[$kind]->map(fn ($row) => [$row->label, $row->expected, $row->recorded, $row->average === null ? null : round($row->average, 2),
                    $stats['minimum'] === null ? null : AcademicStatistics::ratio($row->approved, $row->recorded), AcademicStatistics::ratio($row->recorded, $row->expected)])];
        }
        if ($kind === 'attendance') {
            return [['Unidad', 'Marcas esperadas', 'Marcas registradas', 'Fallas', 'Asistencia (%)'],
                $stats['attendance']->map(fn ($row) => [$row->unit, $row->expected, $row->recorded, $row->absences, $row->percentage])];
        }
        if ($kind === 'promotion') {
            return [['Indicador anual', 'Valor'], $stats['promotion'] ? $stats['promotion']['outcomes']->map(fn ($n, $code) => [AnnualResults::OUTCOMES[$code], $n])->values()
                ->concat([['Tasa de promoción (%)', $stats['promotion']['rate']], ['Promedio definitivo', $stats['promotion']['annual']->average],
                    ['Aprobación definitiva (%)', $stats['promotion']['approval']]]) : [['Sin cierre consolidado', null]]];
        }
        if ($kind === 'followups') {
            return [['Estudiante', 'Grupo', 'Regla', 'Valor observado', 'Umbral', 'Estado', 'Responsable'],
                (clone $stats['alerts'])->orderBy('student.last_name')->orderBy('student.first_name')->orderBy('alert.rule')->cursor()
                    ->map(fn ($row) => [$row->last_name.', '.$row->first_name, $row->code, AcademicStatistics::RULES[$row->rule], $row->observed, $row->threshold,
                        AcademicStatistics::STATUSES[$row->status ?? 'pending'], $row->responsible_name])];
        }
        $grades = $stats['grades'];

        return [['Indicador', 'Valor'], [
            ['Matrículas', $stats['counts']->enrolled], ['Activas', $stats['counts']->active], ['Retiradas', $stats['counts']->retired],
            ['Grupos', $stats['totals']->groups], ['Docentes activos', $stats['totals']->teachers], ['Notas esperadas', $grades->expected], ['Notas registradas', $grades->recorded],
            ['Promedio del período', $grades->average === null ? null : round($grades->average,2)],
            ['Aprobación (%)', $stats['minimum'] === null ? null : AcademicStatistics::ratio($grades->approved,$grades->recorded)],
            ['Cobertura (%)', AcademicStatistics::ratio($grades->recorded,$grades->expected)],
        ]];
    }
}
