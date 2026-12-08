<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Period;
use App\Models\YearSubject;
use Illuminate\Support\Facades\DB;

class GroupReport
{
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

        $reports = $enrollments->mapWithKeys(function ($enrollment) use ($subjects, $period) {
            $scores = $enrollment->scores->groupBy('subject_id')->map(fn ($items) => $items->keyBy('period_id'));
            $current = $subjects->map(fn ($subject) => $scores->get($subject->subject_id)?->get($period->id))->filter();
            $average = $current->isEmpty() ? null : round($current->avg('numeric_score'), 1);

            return [$enrollment->id => [
                'enrollment' => $enrollment,
                'scores' => $scores,
                'average' => $average,
                'complete' => $subjects->isNotEmpty() && $current->count() === $subjects->count(),
                'directorNote' => $enrollment->directorObservations->first(),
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

        return compact('group', 'period', 'periods', 'subjects', 'reports', 'gradeName', 'policy', 'annual');
    }
}
