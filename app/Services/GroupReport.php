<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Period;

class GroupReport
{
    public function prepare(Group $group, Period $period): array
    {
        $group->loadMissing('grade.subjects', 'directorTeacher.user', 'academicYear');
        $subjects = $group->grade->subjects->sortBy('name');
        $periods = $group->academicYear->periods()->where('number', '<=', $period->number)->orderBy('number')->get();
        $enrollments = $group->enrollments()->where('status', 'active')
            ->with(['student', 'scores' => fn ($query) => $query->whereIn('period_id', $periods->modelKeys()),
                'directorObservations' => fn ($query) => $query->where('period_id', $period->id)])
            ->get()->sortBy('student.display_name', SORT_NATURAL | SORT_FLAG_CASE);

        $reports = $enrollments->mapWithKeys(function ($enrollment) use ($subjects, $period) {
            $scores = $enrollment->scores->groupBy('subject_id')->map(fn ($items) => $items->keyBy('period_id'));
            $current = $subjects->map(fn ($subject) => $scores->get($subject->id)?->get($period->id))->filter();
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
        foreach ($reports->where('complete', true)->sortByDesc('average') as $id => $report) {
            $position++;
            if ($report['average'] !== $previous) {
                $rank = $position;
                $previous = $report['average'];
            }
            $ranks[$id] = $rank;
        }
        $reports = $reports->map(fn ($report, $id) => $report + ['rank' => $ranks[$id] ?? null]);

        return compact('group', 'period', 'periods', 'subjects', 'reports');
    }
}
