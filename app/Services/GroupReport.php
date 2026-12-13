<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Period;
use App\Models\YearSubject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GroupReport
{
    /**
     * @param  array<int, string>  $subjects  Names by subject ID.
     * @return list<array{student: string, subject: string, scores: array<int, float|null>, sum: float|null, average: float|null}>
     */
    public function annualRows(Group $group, Collection $periods, array $subjects): array
    {
        $periodIds = $periods->pluck('id', 'number');
        $enrollments = $group->enrollments()->where('status', 'active')
            ->with(['student', 'scores' => fn ($query) => $query->whereIn('period_id', $periodIds)
                ->whereIn('subject_id', array_keys($subjects))])
            ->get()->sortBy('student.display_name', SORT_NATURAL | SORT_FLAG_CASE);

        $rows = [];
        foreach ($enrollments as $enrollment) {
            $bySubject = $enrollment->scores->groupBy('subject_id');
            foreach ($subjects as $subjectId => $subject) {
                $byPeriod = $bySubject->get($subjectId, collect())->pluck('numeric_score', 'period_id');
                $scores = [];
                foreach ([1, 2, 3, 4] as $number) {
                    $score = $byPeriod->get($periodIds->get($number));
                    $scores[$number] = $score === null ? null : (float) $score;
                }
                $sum = in_array(null, $scores, true) ? null : round(array_sum($scores), 1);
                $rows[] = [
                    'student' => $enrollment->student->display_name, 'subject' => $subject,
                    'scores' => $scores, 'sum' => $sum, 'average' => $sum === null ? null : $sum / 4,
                ];
            }
        }

        return $rows;
    }

    public function prepare(Group $group, Period $period, ?int $individual = null): array
    {
        $group->loadMissing('grade', 'directorTeacher.user', 'academicYear');
        $subjects = YearSubject::forGroup($group)->with('subject')->orderBy('subject_name')->get();
        $gradeName = $subjects->first()?->grade_name ?? $group->grade->name;
        $policy = $group->academicYear->assessmentPolicy();
        $periods = $group->academicYear->periods()->where('number', '<=', $period->number)->orderBy('number')->get();
        $enrollments = $group->enrollments()->where(fn ($query) => $query->where('status', 'active')->when($individual !== null, fn ($query) => $query->orWhere('id', $individual)))
            ->with(['student', 'scores' => fn ($query) => $query->whereIn('period_id', $periods->modelKeys()),
                'directorObservations' => fn ($query) => $query->where('period_id', $period->id)])
            ->get()->sortBy('student.display_name', SORT_NATURAL | SORT_FLAG_CASE);

        $attendance = app(AttendanceSummary::class);
        $context = $attendance->context([$period->id], $enrollments->modelKeys());
        $absenceSource = $context['rules']->get($period->id)?->source ?? 'manual';

        $reports = $enrollments->mapWithKeys(function ($enrollment) use ($subjects, $period, $attendance, $context) {
            $scores = $enrollment->scores->groupBy('subject_id')->map(fn ($items) => $items->keyBy('period_id'));
            $current = $subjects->map(fn ($subject) => $scores->get($subject->subject_id)?->get($period->id))->filter();
            $average = $current->isEmpty() ? null : round($current->avg('numeric_score'), 1);

            return [$enrollment->id => [
                'enrollment' => $enrollment,
                'scores' => $scores,
                'average' => $average,
                'complete' => $subjects->isNotEmpty() && $current->count() === $subjects->count(),
                'directorNote' => $enrollment->directorObservations->first(),
                'absence_by_subject' => $subjects->mapWithKeys(function ($subject) use ($attendance, $context, $period, $enrollment, $scores): array {
                    $score = $scores->get($subject->subject_id)?->get($period->id);
                    $manual = $score?->manual_absences_recorded ? $score->absences : null;

                    return [$subject->subject_id => $attendance->count($context, $enrollment->id, $period->id, $subject->subject_id, $manual)];
                })->all(),
                'daily_absences' => $attendance->count($context, $enrollment->id, $period->id, 0, null),
            ]];
        });

        $ranks = [];
        $position = 0;
        $rank = 0;
        $previous = null;
        foreach ($reports->where('complete', true)->where('enrollment.status', 'active')->sortByDesc('average') as $id => $report) {
            $position++;
            if ($report['average'] !== $previous) {
                $rank = $position;
                $previous = $report['average'];
            }
            $ranks[$id] = $rank;
        }
        $reports = $reports->map(fn ($report, $id) => $report + ['rank' => $ranks[$id] ?? null]);

        $annual = collect();
        $closure = DB::table('year_closures')->where('academic_year_id', $group->academic_year_id)->latest('id')->first(['id', 'settings']);
        if ($closure !== null) {
            $policy = json_decode($closure->settings, true, flags: JSON_THROW_ON_ERROR);
            $annual = DB::table('annual_results')->where('year_closure_id', $closure->id)->whereIn('enrollment_id', $reports->keys())
                ->get()->mapWithKeys(fn (object $result): array => [$result->enrollment_id => [
                    'outcome' => $result->outcome, 'snapshot' => json_decode($result->snapshot, true, flags: JSON_THROW_ON_ERROR),
                ]]);
        }

        return compact('group', 'period', 'periods', 'subjects', 'reports', 'gradeName', 'policy', 'annual', 'absenceSource');
    }
}
