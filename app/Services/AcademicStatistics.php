<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Period;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AcademicStatistics
{
    public const RULES = [
        'low' => 'Notas por debajo del mínimo',
        'failed' => 'Varias asignaturas no aprobadas',
        'pending' => 'Evaluaciones pendientes',
        'decline' => 'Descenso entre períodos',
        'days' => 'Inasistencias recurrentes por jornada',
        'classes' => 'Inasistencias recurrentes por clase',
    ];

    public const STATUSES = ['pending' => 'Pendiente de revisión', 'tracking' => 'En seguimiento', 'resolved' => 'Atendida'];

    public function __construct(private readonly AttendanceSummary $attendance) {}

    public function catalogue(AcademicYear $year, User $user): Builder
    {
        return DB::table('groups as g')->join('grades as grade', 'grade.id', '=', 'g.grade_id')
            ->leftJoin('year_subjects as plan', fn ($j) => $j->on('plan.grade_id', '=', 'g.grade_id')->on('plan.academic_year_id', '=', 'g.academic_year_id'))
            ->leftJoin('teacher_subject_group as assignment', fn ($j) => $j->on('assignment.group_id', '=', 'g.id')
                ->on('assignment.subject_id', '=', 'plan.subject_id')->on('assignment.academic_year_id', '=', 'g.academic_year_id'))
            ->where('g.academic_year_id', $year->id)
            ->when($user->role !== 'admin', fn ($q) => $q->where('assignment.teacher_id', $user->teacher?->id ?? 0));
    }

    public function filtered(Builder $query, array $filters): Builder
    {
        foreach (['grade' => 'g.grade_id', 'group' => 'g.id', 'subject' => 'plan.subject_id', 'area' => 'plan.area_name', 'teacher' => 'assignment.teacher_id'] as $key => $field) {
            if (isset($filters[$key])) {
                $query->where($field, $filters[$key]);
            }
        }

        return $query;
    }

    private function cohort(Builder $scope, array $filters): Builder
    {
        return (clone $scope)->join('enrollments as enrolled', fn ($j) => $j->on('enrolled.group_id', '=', 'g.id')
            ->on('enrolled.academic_year_id', '=', 'g.academic_year_id'))
            ->when(($filters['status'] ?? 'all') !== 'all', fn ($q) => $q->where('enrolled.status', $filters['status'] ?? 'all'));
    }

    private function slots(Builder $cohort, int $period): Builder
    {
        return (clone $cohort)->whereNotNull('plan.subject_id')->leftJoin('scores as mark', fn ($j) => $j
            ->on('mark.enrollment_id', '=', 'enrolled.id')->on('mark.subject_id', '=', 'plan.subject_id')->where('mark.period_id', $period));
    }

    public function summary(AcademicYear $year, Period $period, User $user, array $filters): array
    {
        $policy = $year->assessmentPolicy();
        $scope = $this->filtered($this->catalogue($year, $user), $filters);
        $cohort = $this->cohort($scope, $filters);
        $slots = $this->slots($cohort, $period->id);
        $minimum = isset($policy['minimum']) ? (float) $policy['minimum'] : null;
        $grades = $this->metrics(clone $slots, $minimum)->first();
        $counts = DB::query()->fromSub((clone $cohort)->select('enrolled.id', 'enrolled.status')->distinct(), 'cohort')
            ->selectRaw("count(*) as enrolled, count(case when status='active' then 1 end) as active, count(case when status='retired' then 1 end) as retired")->first();
        $totals = (clone $scope)->leftJoin('teachers as visible_teacher', 'visible_teacher.id', '=', 'assignment.teacher_id')
            ->leftJoin('users as account', 'account.id', '=', 'visible_teacher.user_id')
            ->selectRaw('count(distinct g.id) as groups, count(distinct case when account.is_active = 1 then account.id end) as teachers')->first();
        $distribution = array_fill_keys(['Bajo', 'Básico', 'Alto', 'Superior'], 0);
        foreach ((clone $slots)->whereNotNull('mark.numeric_score')->groupBy('mark.numeric_score')
            ->selectRaw('mark.numeric_score as score, count(*) as quantity')->get() as $bucket) {
            $distribution[Performance::label($bucket->score, $policy['scale'] ?? null)] += $bucket->quantity;
        }
        $groups = $this->metrics((clone $slots)->select('g.id', 'g.code as label', 'grade.name as grade')->groupBy('g.id', 'g.code', 'grade.name'), $minimum)->orderByDesc('average')->orderBy('label')->get();
        $subjects = $this->metrics((clone $slots)->select('plan.subject_id as id', 'plan.subject_name as label', 'plan.area_name as area')
            ->groupBy('plan.subject_id', 'plan.subject_name', 'plan.area_name'), $minimum)->orderByRaw('1.0 * (recorded-approved) / NULLIF(recorded,0) DESC')->orderBy('label')->get();
        $levels = $this->metrics((clone $slots)->select('grade.id', 'grade.name as label')->groupBy('grade.id', 'grade.name'), $minimum)->orderBy('grade.numeric_level')->get();
        $trend = $this->metrics((clone $cohort)->whereNotNull('plan.subject_id')
            ->join('periods as p', 'p.academic_year_id', '=', 'g.academic_year_id')
            ->leftJoin('scores as mark', fn ($j) => $j->on('mark.enrollment_id', '=', 'enrolled.id')->on('mark.subject_id', '=', 'plan.subject_id')->on('mark.period_id', '=', 'p.id'))
            ->select('p.number', 'p.name as label')->groupBy('p.number', 'p.name'), $minimum)->orderBy('p.number')->get();
        $previous = $year->periods()->where('number', $period->number - 1)->value('id');
        $variation = $previous ? $this->paired(clone $slots, $previous)
            ->selectRaw('avg(mark.numeric_score-previous.numeric_score) as delta, count(*) as pairs')->first() : null;
        $attendance = $this->attendanceMetrics($period, $cohort, $user, $filters);
        $promotion = $this->promotion($year, $cohort, $user, $filters);
        $absenceSource = $this->attendance->rules([$period->id])->get($period->id)?->source ?? 'manual';
        $alerts = $this->alerts($year, $period, $user, $filters, $cohort, $minimum);

        return compact('policy', 'minimum', 'grades', 'counts', 'totals', 'distribution', 'groups', 'subjects', 'levels', 'trend', 'attendance', 'promotion', 'alerts', 'absenceSource', 'variation');
    }

    public function teacherStudents(AcademicYear $year, Period $period, User $user, array $filters): Builder
    {
        $cohort = $this->cohort($this->filtered($this->catalogue($year, $user), $filters), $filters);
        $query = $this->slots($cohort, $period->id)->join('students as learner', 'learner.id', '=', 'enrolled.student_id')
            ->select('enrolled.id', 'learner.first_name', 'learner.last_name', 'g.code')
            ->groupBy('enrolled.id', 'learner.first_name', 'learner.last_name', 'g.code');
        $minimum = $year->assessmentPolicy()['minimum'] ?? null;

        return $this->metrics($query, $minimum)->havingRaw('expected > recorded OR recorded > approved AND ? IS NOT NULL', [$minimum])
            ->orderBy('learner.last_name')->orderBy('learner.first_name')->orderBy('enrolled.id');
    }

    private function paired(Builder $slots, int $previous): Builder
    {
        return $slots->join('scores as previous', fn ($j) => $j->on('previous.enrollment_id', '=', 'enrolled.id')
            ->on('previous.subject_id', '=', 'plan.subject_id')->where('previous.period_id', $previous))->whereNotNull('mark.numeric_score');
    }

    private function metrics(Builder $query, ?float $minimum): Builder
    {
        return $query->selectRaw('count(*) as expected, count(mark.numeric_score) as recorded, avg(mark.numeric_score) as average, count(case when mark.numeric_score >= ? then 1 end) as approved', [$minimum])
            ->selectRaw('sum(case when mark.manual_absences_recorded=1 then mark.absences end) as manual_absences');
    }

    private function attendanceQuery(Period $period, Builder $cohort, User $user, array $filters): Builder
    {
        $query = $this->attendance->marks([$period->id]);
        $classes = (clone $cohort)->whereNotNull('plan.subject_id')->selectRaw('enrolled.id as enrollment_id, g.id as group_id, plan.subject_id as subject_id')->distinct();
        $query->where(function ($eligible) use ($classes, $cohort, $user, $filters): void {
            $eligible->whereExists(DB::query()->fromSub($classes, 'allowed')->selectRaw('1')
                ->whereColumn('allowed.enrollment_id', 'mark.enrollment_id')->whereColumn('allowed.group_id', 'session.group_id')->whereColumn('allowed.subject_id', 'session.subject_id'));
            if ($user->role === 'admin' && empty($filters['subject']) && empty($filters['area']) && empty($filters['teacher'])) {
                $eligible->orWhere(fn ($q) => $q->whereNull('session.subject_id')->whereExists(DB::query()
                    ->fromSub((clone $cohort)->selectRaw('enrolled.id as enrollment_id, g.id as group_id')->distinct(), 'allowed_days')
                    ->selectRaw('1')->whereColumn('allowed_days.enrollment_id', 'mark.enrollment_id')->whereColumn('allowed_days.group_id', 'session.group_id')));
            }
        });

        return DB::query()->fromSub($query, 'presence');
    }

    private function absenceStates(Period $period): array
    {
        return json_decode($this->attendance->rules([$period->id])->get($period->id)?->absence_states ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    private function attendanceMetrics(Period $period, Builder $cohort, User $user, array $filters): Collection
    {
        $rule = $this->attendance->rules([$period->id])->get($period->id);
        if (! $rule) {
            return collect();
        }
        $states = json_decode($rule->absence_states, true, flags: JSON_THROW_ON_ERROR);
        $counted = $states ? 'effective IN ('.implode(',', array_fill(0, count($states), '?')).')' : '0';

        return $this->attendanceQuery($period, $cohort, $user, $filters)
            ->selectRaw("case when subject_id is null then 'Jornadas' else 'Clases' end as unit, count(*) as expected,
                count(case when effective != 'pending' then 1 end) as recorded, count(case when {$counted} then 1 end) as absences", $states)
            ->groupBy('unit')->get()->map(function ($row) {
                $row->percentage = $row->recorded === $row->expected ? self::ratio($row->recorded - $row->absences, $row->recorded) : null;

                return $row;
            });
    }

    private function promotion(AcademicYear $year, Builder $cohort, User $user, array $filters): ?array
    {
        if ($user->role !== 'admin' || ! $year->finalized_at) {
            return null;
        }
        $closure = DB::table('year_closures')->where('academic_year_id', $year->id)->whereNull('reopened_at')->latest('id')->value('id');
        if (! $closure) {
            return null;
        }
        $results = DB::table('annual_results')->where('year_closure_id', $closure)
            ->whereIn('enrollment_id', (clone $cohort)->select('enrolled.id')->distinct());
        $outcomes = (clone $results)->groupBy('outcome')->selectRaw('outcome, count(*) as quantity')->pluck('quantity', 'outcome');
        $eligible = ($outcomes['promoted'] ?? 0) + ($outcomes['graduated'] ?? 0) + ($outcomes['not_promoted'] ?? 0);
        $finals = (clone $results)->crossJoin(DB::raw("json_each(annual_results.snapshot, '$.subjects') as subject"))
            ->where('outcome', '!=', 'retired')
            ->when(isset($filters['subject']), fn ($query) => $query->whereRaw("json_extract(subject.value, '$.subject_id') = ?", [(int) $filters['subject']]))
            ->when(isset($filters['area']), fn ($query) => $query->whereRaw("json_extract(subject.value, '$.area_name') = ?", [$filters['area']]));
        if (isset($filters['teacher'])) {
            $finals->whereExists(DB::query()->fromSub((clone $cohort)->whereNotNull('plan.subject_id')
                ->selectRaw('enrolled.id as enrollment_id, plan.subject_id as subject_id')->distinct(), 'matched')
                ->selectRaw('1')->whereColumn('matched.enrollment_id', 'annual_results.enrollment_id')
                ->whereRaw("matched.subject_id = json_extract(subject.value, '$.subject_id')"));
        }
        $annual = $finals->selectRaw("avg(json_extract(subject.value, '$.final')) as average,
            count(json_extract(subject.value, '$.final')) as recorded,
            count(case when json_extract(subject.value, '$.passed') = 1 then 1 end) as approved")->first();

        return ['outcomes' => $outcomes, 'eligible' => $eligible, 'rate' => self::ratio(($outcomes['promoted'] ?? 0) + ($outcomes['graduated'] ?? 0), $eligible),
            'annual' => $annual, 'approval' => self::ratio($annual->approved, $annual->recorded)];

    }

    public function alerts(AcademicYear $year, Period $period, User $user, array $filters, ?Builder $cohort = null, ?float $minimum = null): Builder
    {
        $scope = $this->filtered($this->catalogue($year, $user), $filters);
        $cohort ??= $this->cohort($scope, $filters);
        $minimum ??= $year->assessmentPolicy()['minimum'] ?? null;
        $settings = DB::table('academic_alert_settings')->where('academic_year_id', $year->id)->first();
        $parts = [];
        $slots = $this->slots($cohort, $period->id);
        if ($minimum !== null && ($settings->low_scores ?? false)) {
            $parts[] = (clone $slots)->where('mark.numeric_score', '<', $minimum)->groupBy('enrolled.id')
                ->selectRaw("enrolled.id as enrollment_id, 'low' as rule, count(*) as observed, ? as threshold", [$minimum]);
        }
        if ($minimum !== null && $settings?->failed_threshold) {
            $parts[] = (clone $slots)->where('mark.numeric_score', '<', $minimum)->groupBy('enrolled.id')->havingRaw('count(*) >= ?', [$settings->failed_threshold])
                ->selectRaw("enrolled.id as enrollment_id, 'failed' as rule, count(*) as observed, ? as threshold", [$settings->failed_threshold]);
        }
        if ($settings?->pending_threshold) {
            $parts[] = (clone $slots)->where('enrolled.status', 'active')->whereNull('mark.numeric_score')->groupBy('enrolled.id')->havingRaw('count(*) >= ?', [$settings->pending_threshold])
                ->selectRaw("enrolled.id as enrollment_id, 'pending' as rule, count(*) as observed, ? as threshold", [$settings->pending_threshold]);
        }
        $previous = $settings?->decline_threshold ? $year->periods()->where('number', $period->number - 1)->value('id') : null;
        if ($previous) {
            $parts[] = $this->paired(clone $slots, $previous)->groupBy('enrolled.id')->havingRaw('avg(previous.numeric_score-mark.numeric_score) >= CAST(? AS REAL)', [$settings->decline_threshold])
                ->selectRaw("enrolled.id as enrollment_id, 'decline' as rule, round(avg(previous.numeric_score-mark.numeric_score), 3) as observed, ? as threshold", [$settings->decline_threshold]);
        }
        $states = $settings?->absence_threshold ? $this->absenceStates($period) : [];
        if ($states) {
            $count = 'count(case when effective in ('.implode(',', array_fill(0, count($states), '?')).') then 1 end)';
            $parts[] = $this->attendanceQuery($period, $cohort, $user, $filters)->groupBy('enrollment_id', 'rule')
                ->havingRaw("count(case when effective='pending' then 1 end)=0 and {$count} >= ?", [...$states, $settings->absence_threshold])
                ->selectRaw("enrollment_id, case when subject_id is null then 'days' else 'classes' end as rule, {$count} as observed, ? as threshold", [...$states, $settings->absence_threshold]);
        }
        $combined = array_shift($parts) ?? DB::query()->selectRaw("0 as enrollment_id, '' as rule, 0 as observed, 0 as threshold")->whereRaw('0=1');
        foreach ($parts as $part) {
            $combined->unionAll($part);
        }

        return DB::query()->fromSub($combined, 'alert')->join('enrollments as e', 'e.id', '=', 'alert.enrollment_id')
            ->join('students as student', 'student.id', '=', 'e.student_id')->join('groups as team', 'team.id', '=', 'e.group_id')
            ->leftJoin('academic_followups as follow', fn ($j) => $j->on('follow.enrollment_id', '=', 'alert.enrollment_id')->on('follow.rule', '=', 'alert.rule')
                ->where('follow.period_id', $period->id)->where('follow.scope', $this->scope($user, $filters)))
            ->select('alert.*', 'student.first_name', 'student.last_name', 'team.code', 'follow.status', 'follow.observation', 'follow.responsible_name');
    }

    public function scope(User $user, array $filters): string
    {
        $dimensions = array_intersect_key($filters, array_flip(['grade', 'group', 'subject', 'area', 'teacher', 'status']));
        $dimensions['status'] ??= 'all';
        foreach (['grade', 'group', 'subject', 'teacher'] as $key) {
            if (isset($dimensions[$key])) {
                $dimensions[$key] = (int) $dimensions[$key];
            }
        }
        ksort($dimensions);

        return hash('sha256',json_encode([$user->role === 'admin' ? 0 : $user->id, $dimensions],JSON_THROW_ON_ERROR));
    }

    public static function ratio(int $numerator, int $denominator): ?float
    {
        return $denominator ? round(100 * $numerator / $denominator, 1) : null;
    }
}
