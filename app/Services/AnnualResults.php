<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnnualResults
{
    public const OUTCOMES = [
        'pending' => 'Pendiente de evaluación',
        'promoted' => 'Promovido',
        'not_promoted' => 'No promovido',
        'recovery_pending' => 'Pendiente de recuperación',
        'retired' => 'Retirado',
        'special' => 'Caso especial',
        'graduated' => 'Egresado',
    ];

    public function preview(AcademicYear $year): array
    {
        $policy = $year->assessmentPolicy();
        $periods = $year->periods()->orderBy('number')->get();
        $issues = [];
        $weightsValid = $periods->pluck('number')->all() === [1, 2, 3, 4] && $periods->sum('weight') === 100
            && $periods->every(fn ($period): bool => $period->weight > 0);
        if (! $weightsValid) {
            $issues[] = 'Se requieren los cuatro períodos, con pesos positivos que sumen 100 %.';
        }
        if ($policy === null) {
            $issues[] = 'Configura los criterios institucionales antes de calcular los resultados.';
        }
        if ($periods->contains('is_active', true)) {
            $issues[] = 'Cierra el período que sigue abierto antes de confirmar el cierre anual.';
        }

        $curriculum = $year->curriculum()->orderBy('id')->get();
        $missingAreas = array_diff(array_keys($policy['areas'] ?? []), $curriculum->pluck('area_name')->all());
        if ($missingAreas !== []) {
            $issues[] = 'Áreas configuradas que no existen en el plan anual: '.implode(', ', $missingAreas).'.';
        }
        $plans = $curriculum->groupBy('grade_id');
        $enrollments = Enrollment::whereBelongsTo($year)->with(['group.grade', 'student', 'scores'])
            ->orderBy('id')->get();
        $recoveries = DB::table('academic_recoveries')->whereIn('enrollment_id', $enrollments->modelKeys())->orderBy('id')->get()
            ->groupBy(['enrollment_id', 'year_subject_id']);
        $decisions = DB::table('promotion_decisions')->whereIn('enrollment_id', $enrollments->modelKeys())->get()->keyBy('enrollment_id');
        $attendance = app(AttendanceSummary::class);
        $attendanceContext = $attendance->context($periods->modelKeys(), $enrollments->modelKeys());
        $items = [];
        foreach ($enrollments as $enrollment) {
            $plan = $plans->get($enrollment->group->grade_id, collect());
            $item = $this->student($enrollment, $plan, $periods, $weightsValid ? $policy : null, $recoveries->get($enrollment->id, collect()), $attendanceContext, $attendance);
            $decision = $decisions->get($enrollment->id);
            $item['decision'] = $decision?->basis === $item['basis'] ? $decision->outcome : null;
            $item['decision_reason'] = $item['decision'] !== null ? $decision->reason : null;
            $items[$enrollment->id] = $item;
        }

        $signature = $this->sign([$year->id, $policy,
            $periods->map->only(['id', 'number', 'name', 'weight', 'is_active'])->all(), $issues, $items]);

        return compact('policy', 'periods', 'issues', 'items', 'signature');
    }

    private function student(Enrollment $enrollment, Collection $plan, Collection $periods, ?array $policy, Collection $recoveries, array $attendanceContext, AttendanceSummary $attendance): array
    {
        $group = $enrollment->group;
        $level = $plan->first()?->grade_level ?? $group->grade->numeric_level;
        $retired = $enrollment->status === 'retired' || $enrollment->student->status === 'retired';
        $scores = $enrollment->scores->groupBy('subject_id')->map(fn ($items) => $items->keyBy('period_id'));
        $issues = [];
        if ($plan->isEmpty()) {
            $issues[] = 'El grado no tiene plan de estudios para este año.';
        }
        if ($group->academic_year_id !== $enrollment->academic_year_id
            || $enrollment->scores->contains(fn ($score): bool => ! $periods->contains('id', $score->period_id) || ! $plan->contains('subject_id', $score->subject_id))) {
            $issues[] = 'Hay calificaciones o matrículas fuera del año o del plan correspondiente.';
        }

        if ($enrollment->scores->contains(fn ($score): bool => $score->numeric_score < 1 || $score->numeric_score > 5 || $score->absences < 0)) {
            $issues[] = 'Hay valores de notas o fallas fuera de rango.';
        }

        $subjects = [];
        foreach ($plan as $subject) {
            $notes = $scores->get($subject->subject_id, collect());
            $result = $subject->only(['id', 'subject_id', 'subject_name', 'area_name', 'weekly_hours']);
            $result['period_scores'] = $periods->mapWithKeys(fn ($period): array => [$period->number => $notes->get($period->id)?->numeric_score])->all();
            $result['period_detail'] = $periods->mapWithKeys(function ($period) use ($notes, $attendance, $attendanceContext, $enrollment, $subject): array {
                $score = $notes->get($period->id);

                return [$period->number => [
                    'numeric_score' => $score?->numeric_score, 'observation' => $score?->observation,
                    'absences' => $attendance->count($attendanceContext, $enrollment->id, $period->id, $subject->subject_id,
                        $score?->manual_absences_recorded ? $score->absences : null),
                    'absence_source' => $attendanceContext['rules']->get($period->id)?->source ?? 'manual',
                ]];
            })->all();
            $subjectAbsences = collect($result['period_detail'])->pluck('absences');
            $result['absences'] = collect($result['period_detail'])->pluck('absence_source')->unique()->count() === 1
                && ! $subjectAbsences->containsStrict(null) ? $subjectAbsences->sum() : null;
            $missing = $periods->reject(fn ($period): bool => $notes->has($period->id))->pluck('number')->all();
            if ($subject->weekly_hours === null) {
                $issues[] = $subject->subject_name.': intensidad horaria sin confirmar.';
            }
            if ($missing !== []) {
                $issues[] = $subject->subject_name.': faltan períodos '.implode(', ', $missing).'.';
            }
            $result += $this->subjectResult($subject->id, $periods, $notes, $missing === [] ? $policy : null, $recoveries->get($subject->id, collect()));
            $subjects[$subject->subject_id] = $result;
        }

        $absencePeriods = [];
        foreach ($periods as $period) {
            $source = $attendanceContext['rules']->get($period->id)?->source ?? 'manual';
            $values = collect($subjects)->pluck('period_detail.'.$period->number.'.absences');
            $absencePeriods[$period->number] = [
                'source' => $source,
                'count' => $source === 'daily' ? $attendance->count($attendanceContext, $enrollment->id, $period->id, 0, null)
                    : ($values->isEmpty() || $values->containsStrict(null) ? null : $values->sum()),
            ];
        }
        $counts = collect($absencePeriods)->pluck('count');
        $absenceCount = collect($absencePeriods)->pluck('source')->unique()->count() === 1 && ! $counts->containsStrict(null)
            ? $counts->sum() : null;
        if (($policy['max_absences'] ?? null) !== null && $absenceCount === null && ! $retired) {
            $issues[] = 'No se puede aplicar el máximo anual de fallas con registros incompletos o fuentes distintas.';
        }
        $average = null;
        $failures = null;
        $criteria = [];
        $recommendation = $retired ? 'retired' : 'pending';
        if ($policy !== null && $issues === [] && $subjects !== []) {
            $marks = collect($subjects);
            $average = $this->round($marks->avg('final'), $policy);
            $failures = $marks->where('passed', false)->count();
            if ($failures > $policy['allowed_failed']) {
                $criteria[] = 'Supera el número de materias no aprobadas permitido.';
            }
            foreach ($policy['areas'] as $area => $minimum) {
                $members = $marks->where('area_name', $area);
                if ($members->isNotEmpty() && $this->round($members->avg('final'), $policy) < $minimum) {
                    $criteria[] = "El área {$area} no alcanza {$minimum}.";
                }
            }
            if (($policy['annual_minimum'] ?? null) !== null && $average < $policy['annual_minimum']) {
                $criteria[] = 'El promedio general anual no alcanza el mínimo.';
            }
            $attendanceBlocked = $policy['max_absences'] !== null && $absenceCount > $policy['max_absences'];
            if ($policy['max_absences'] !== null && $absenceCount > $policy['max_absences']) {
                $criteria[] = 'Supera el máximo anual de fallas.';
            }
            if (! $retired) {
                $recommendation = match (true) {
                    $criteria === [] => $level === 11 ? 'graduated' : 'promoted',
                    ! $attendanceBlocked && $marks->contains('can_recover', true) => 'recovery_pending',
                    default => 'not_promoted',
                };
            }
        }

        $basis = $this->fingerprint([$enrollment->id, $enrollment->status, $group->id, $level, $policy, $subjects, $absencePeriods, $criteria, $recommendation]);

        return [
            'student_id' => $enrollment->student_id, 'student_name' => $enrollment->student->display_name,
            'student_full_name' => $enrollment->student->first_name.' '.$enrollment->student->last_name,
            'group_id' => $group->id, 'group_code' => $group->code,
            'grade_name' => $plan->first()?->grade_name ?? $group->grade->name, 'grade_level' => $level,
            'subjects' => $subjects, 'average' => $average, 'absences' => $absenceCount, 'absence_periods' => $absencePeriods, 'failures' => $failures,
            'issues' => $issues, 'criteria' => $criteria, 'recommendation' => $recommendation, 'basis' => $basis,
        ];
    }

    private function subjectResult(int $planId, Collection $periods, Collection $notes, ?array $policy, Collection $recoveries): array
    {
        if ($policy === null) {
            return ['raw' => null, 'original' => null, 'final' => null, 'passed' => null, 'performance' => null, 'attempts' => 0, 'can_recover' => false, 'recovery_basis' => null, 'applied_recovery_id' => null];
        }

        $weighted = $periods->sum(fn ($period): int => (int) round($notes[$period->id]->numeric_score * 10) * $period->weight);
        $raw = $weighted / 1000;
        $original = $this->round($raw, $policy);
        $basis = $this->fingerprint([$planId, $weighted]);
        $attempts = $recoveries->where('basis', $basis);
        $applicable = $attempts->take($policy['recovery_attempts']);
        $applied = $policy['recovery_mode'] === 'replace' ? $applicable->last() : $applicable->sortByDesc('recovery_score')->first();
        $final = $original;
        if ($applied !== null) {
            $recovered = $this->round((float) $applied->recovery_score, $policy);
            $final = match ($policy['recovery_mode']) {
                'replace' => $recovered,
                'capped' => max($original, min($policy['minimum'], $recovered)),
                default => max($original, $recovered),
            };
        }
        $passed = $final >= $policy['minimum'];

        return [
            'raw' => $raw, 'original' => $original, 'final' => $final, 'passed' => $passed,
            'performance' => Performance::label($final, $policy['scale']), 'attempts' => $attempts->count(),
            'can_recover' => ! $passed && $original >= $policy['recovery_minimum'] && $attempts->count() < $policy['recovery_attempts'],
            'recovery_basis' => $basis, 'applied_recovery_id' => $applied?->id,
        ];
    }

    private function round(float $value, array $policy): float
    {
        return round($value, $policy['precision'], PHP_ROUND_HALF_UP);
    }

    private function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function sign(array $data): string
    {
        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), config('app.key'));
    }
}
