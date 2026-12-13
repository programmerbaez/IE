<?php

namespace App\Http\Controllers;

use App\Http\Requests\AcademicRowsRequest;
use App\Models\AcademicYear;
use App\Models\DirectorObservation;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\Period;
use App\Models\Score;
use App\Models\TeachingAssignment;
use App\Models\YearSubject;
use App\Services\AttendanceRegister;
use App\Services\AttendanceSummary;
use App\Services\AuditOperation;
use App\Services\GroupReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AcademicController extends Controller
{
    public function dashboard(Request $request)
    {
        $year = AcademicYear::where('is_current', true)->first();
        $groups = $assignments = collect();
        $counts = [];
        if ($request->user()->role === 'admin') {
            return app(StatisticsController::class)->index($request);
        }
        if ($teacher = $request->user()->teacher) {
            $groups = $teacher->directedGroups()->with('academicYear', 'grade')->get()->sortBy('code', SORT_NATURAL);
            $assignments = $teacher->assignments()->with('group.academicYear', 'subject')->get()->sortBy('group.code', SORT_NATURAL);
        }

        return view('ie.dashboard', compact('year', 'groups', 'assignments', 'counts'));
    }

    private function period(Group $group, ?Period $period): ?Period
    {
        if ($period) {
            abort_unless($period->academic_year_id === $group->academic_year_id, 404);

            return $period;
        }

        return $group->academicYear->periods()->orderByDesc('is_active')->orderBy('number')->first();
    }

    private function canGrade(Request $request, TeachingAssignment $assignment): void
    {
        abort_unless($request->user()->role === 'teacher' && $request->user()->teacher?->id === $assignment->teacher_id, 403);
    }

    private function canDirect(Request $request, Group $group): void
    {
        $user = $request->user();
        abort_unless($user->role === 'admin' || ($group->director_teacher_id !== null && $user->teacher?->id === $group->director_teacher_id), 403);
    }

    public function sheets(Request $request)
    {
        $teacher = $request->user()->teacher;
        $assignments = $teacher?->assignments()->with('group.academicYear', 'subject')->get()->sortBy('group.code', SORT_NATURAL) ?? collect();

        return view('ie.dashboard', ['year' => null, 'groups' => collect(), 'counts' => [], 'assignments' => $assignments, 'heading' => 'Mis asignaturas']);
    }

    public function groups(Request $request)
    {
        $query = $request->user()->role === 'admin'
            ? Group::query()
            : Group::where('director_teacher_id', $request->user()->teacher?->id)->whereNotNull('director_teacher_id');
        $groups = $query->with('academicYear', 'grade')->get()->sortBy('code', SORT_NATURAL);

        return view('ie.dashboard', ['year' => null, 'groups' => $groups, 'counts' => [], 'assignments' => collect(), 'heading' => $request->user()->role === 'admin' ? 'Consolidados' : 'Mi grupo']);
    }

    public function sheet(Request $request, GroupReport $report, TeachingAssignment $assignment, ?Period $period = null)
    {
        $this->canGrade($request, $assignment);
        $group = $assignment->group;
        $periods = $group->academicYear->periods()->orderBy('number')->get();
        $subjectName = YearSubject::forGroup($group)->where('subject_id', $assignment->subject_id)->value('subject_name') ?? $assignment->subject->name;
        if ($period === null && $request->boolean('annual')) {
            $annualRows = $report->annualRows($group, $periods, [$assignment->subject_id => $subjectName]);

            return view('ie.sheet', compact('assignment', 'group', 'period', 'periods', 'subjectName', 'annualRows'));
        }
        $period = $this->period($group, $period);
        $enrollments = $group->enrollments()->where('status', 'active')
            ->with(['student', 'scores' => fn ($q) => $q->where('subject_id', $assignment->subject_id)->where('period_id', $period?->id)])
            ->get()->sortBy('student.display_name', SORT_NATURAL | SORT_FLAG_CASE);

        $scale = $group->academicYear->assessmentPolicy()['scale'] ?? null;

        $attendance = app(AttendanceSummary::class);
        $context = $attendance->context($period ? [$period->id] : [], $enrollments->modelKeys());
        $source = $period ? ($context['rules']->get($period->id)?->source ?? 'manual') : 'manual';
        $calculated = $source === 'manual' ? [] : $enrollments->mapWithKeys(fn ($enrollment): array => [
            $enrollment->id => $attendance->count($context, $enrollment->id, $period->id, $source === 'daily' ? 0 : $assignment->subject_id, null),
        ])->all();

        return view('ie.sheet', compact('assignment', 'group', 'period', 'periods', 'enrollments', 'scale', 'subjectName', 'source', 'calculated'));
    }

    public function saveSheet(AcademicRowsRequest $request, TeachingAssignment $assignment, Period $period)
    {
        $this->canGrade($request, $assignment);
        $this->period($assignment->group, $period);

        return $this->saveRows(
            $request, $assignment->group, $period, Score::class,
            ['subject_id' => $assignment->subject_id], ['numeric_score', 'absences', 'observation', 'manual_absences_recorded'],
        );
    }

    public function direction(Request $request, GroupReport $report, Group $group, ?Period $period = null)
    {
        $this->canDirect($request, $group);
        $availablePeriods = $group->academicYear->periods()->orderBy('number')->get();
        if ($period === null && $request->boolean('annual')) {
            $subjects = YearSubject::forGroup($group)->orderBy('subject_name')->pluck('subject_name', 'subject_id')->all();
            $annualRows = $report->annualRows($group, $availablePeriods, $subjects);

            return view('ie.direction', compact('group', 'period', 'availablePeriods', 'annualRows'));
        }
        $period = $this->period($group, $period);
        $data = $period ? $report->prepare($group, $period) : compact('group', 'period');

        return view('ie.direction', $data + compact('availablePeriods'));
    }

    public function saveDirection(AcademicRowsRequest $request, Group $group, Period $period)
    {
        $this->canDirect($request, $group);
        $this->period($group, $period);

        return $this->saveRows($request, $group, $period, DirectorObservation::class, [], ['behavior_score', 'general_observation']);
    }

    private function saveRows(AcademicRowsRequest $request, Group $group, Period $period, string $model, array $context, array $fields): JsonResponse
    {
        $rows = $request->validated('rows');
        $reason = $request->validated('reason');
        $revisions = AuditOperation::run($request->user(), $reason, count($rows), function () use ($request, $group, $period, $model, $context, $fields, $rows, $reason) {
            $period = $period->fresh();
            $group = $group->fresh();
            abort_unless($period && $group && $period->academic_year_id === $group->academic_year_id, 404);
            abort_unless($period->is_active && $group->academicYear->allowsEditing(), 403);

            if ($model === Score::class) {
                $assignment = $request->route('assignment')->fresh();
                abort_unless($assignment && $assignment->group_id === $group->id && $assignment->subject_id === $context['subject_id'], 409, 'La carga académica cambió. Recarga la planilla.');
                $this->canGrade($request, $assignment);
            } else {
                $this->canDirect($request, $group);
            }

            $ids = $group->enrollments()->where('status', 'active')->whereIn('id', array_keys($rows))->pluck('id')->all();
            if (array_diff(array_keys($rows), $ids) !== []) {
                throw ValidationException::withMessages(['rows' => 'Una o más matrículas no pertenecen al grupo activo.']);
            }

            $query = $model::where('period_id', $period->id)->where($context)->whereIn('enrollment_id', $ids);
            $existing = $query->get()->keyBy('enrollment_id');
            $now = now();
            $records = [];
            $provenance = [];
            $manual = $model !== Score::class || (app(AttendanceRegister::class)->rule($period->id)?->source ?? 'manual') === 'manual';
            foreach ($rows as $id => $row) {
                $previous = $existing->get($id);
                abort_unless((int) $row['revision'] === ($previous?->revision ?? 0), 409, 'Otra persona modificó al menos una fila. Recarga la planilla para revisar los cambios. Este envío no se guardó.');

                $values = [];
                foreach ($fields as $field) {
                    $values[$field] = match ($field) {
                        'numeric_score', 'behavior_score' => (float) $row[$field],
                        'absences' => $manual ? (int) ($row[$field] ?? 0) : ($previous?->absences ?? 0),
                        'manual_absences_recorded' => (int) ($manual || (bool) $previous?->manual_absences_recorded),
                        default => $row[$field] ?? null,
                    };
                }
                if ($model === Score::class && $manual && ! isset($row['absences'])) {
                    throw ValidationException::withMessages(['rows' => 'Indica las fallas manuales de cada fila.']);
                }
                if ($previous) {
                    $previous->fill($values);
                    if (! $previous->isDirty($fields)) {
                        continue;
                    }
                    if ($model === Score::class && array_keys($previous->getDirty()) === ['manual_absences_recorded']) {
                        $values['revision'] = $previous->revision + 1;
                        $provenance[] = $previous->id;
                    }
                }
                if ($model === Score::class) {
                    $values['revision'] ??= $previous?->revision ?? 1;
                }
                $records[] = ['enrollment_id' => $id, 'period_id' => $period->id, ...$context, ...$values, 'created_at' => $now, 'updated_at' => $now];
            }

            if ($records !== []) {
                if ($period->consolidated_at !== null && $reason === null) {
                    throw ValidationException::withMessages(['reason' => 'Escribe el motivo para corregir resultados de un período consolidado.']);
                }
                $model::upsert($records, ['enrollment_id', ...array_keys($context), 'period_id'],
                    [...$fields, ...($model === Score::class ? ['revision'] : []), 'updated_at']);
                foreach ($provenance as $scoreId) {
                    AuditOperation::record('scores', $scoreId, 'update', ['manual_absences_recorded' => 0],
                        ['manual_absences_recorded' => 1], $group->academicYear, $group, $period);
                }
            }

            return $query->pluck('revision', 'enrollment_id');
        });

        return response()->json([
            'message' => count($rows) === 1 ? 'Fila guardada.' : 'Cambios guardados.',
            'revisions' => $revisions,
        ]);
    }

    public function download(Request $request, GroupReport $report, Group $group, Period $period, ?Enrollment $enrollment = null)
    {
        $this->canDirect($request, $group);
        $this->period($group, $period);
        $data = $report->prepare($group, $period, $enrollment?->id);
        if ($enrollment) {
            abort_unless($data['reports']->has($enrollment->id), 404);
            $data['reports'] = $data['reports']->only([$enrollment->id]);
        }
        abort_if($data['reports']->isEmpty(), 404);
        $suffix = $enrollment ? '-'.$enrollment->id : '';

        return Pdf::loadView('ie.report', $data)->setPaper('letter')
            ->download("boletines-{$group->academicYear->year}-{$group->code}-P{$period->number}{$suffix}.pdf");
    }
}
