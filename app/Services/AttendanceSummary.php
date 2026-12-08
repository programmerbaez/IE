<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttendanceSummary
{
    public function rules(array $periodIds): Collection
    {
        return DB::table('attendance_period_rules')->whereIntegerInRaw('period_id', $periodIds)->get()->keyBy('period_id');
    }

    public function marks(array $periodIds): Builder
    {
        return DB::table('attendance_marks as mark')->join('attendance_sessions as session', 'session.id', '=', 'mark.attendance_session_id')
            ->join('enrollments as enrollment', 'enrollment.id', '=', 'mark.enrollment_id')
            ->join('students as student', 'student.id', '=', 'enrollment.student_id')
            ->leftJoin('attendance_non_school_days as off', fn ($join) => $join->on('off.period_id', '=', 'session.period_id')->on('off.day', '=', 'session.day'))
            ->whereIntegerInRaw('session.period_id', $periodIds)->whereNull('off.id')->where('session.day', '<=', today()->toDateString())
            ->select(['mark.enrollment_id', 'session.period_id', 'session.subject_id', 'session.subject_name', 'session.day', 'session.slot',
                'student.last_name', 'student.first_name'])
            ->selectRaw(<<<'SQL'
                CASE WHEN mark.status = 'absent' AND EXISTS (
                    SELECT 1 FROM attendance_justifications AS proof WHERE proof.enrollment_id = mark.enrollment_id
                      AND proof.period_id = session.period_id AND proof.group_id = session.group_id AND proof.status = 'approved'
                      AND session.day BETWEEN proof.starts_on AND proof.ends_on
                ) THEN 'excused' ELSE mark.status END AS effective
                SQL);
    }

    public function aggregate(Builder $query): Collection
    {
        $fields = ['enrollment_id', 'period_id', 'subject_id', 'subject_name', 'last_name', 'first_name', 'effective'];

        return DB::query()->fromSub($query, 'effective_marks')->select($fields)->selectRaw('count(*) as quantity')
            ->groupBy($fields)->orderBy('last_name')->orderBy('first_name')->orderBy('subject_name')->get();
    }

    public function indicators(Collection $rows, Collection $rules, bool $perPeriod = false): array
    {
        $items = [];
        $stateLists = $rules->map(fn ($rule): array => json_decode($rule->absence_states, true, flags: JSON_THROW_ON_ERROR));
        foreach ($rows as $row) {
            $quantity = $row->quantity ?? 1;
            $subject = $row->subject_id ?? 0;
            $key = $perPeriod ? "{$row->enrollment_id}:{$row->period_id}:{$subject}" : "{$row->enrollment_id}:{$subject}";
            $items[$key] ??= [
                'enrollment_id' => $row->enrollment_id, 'subject_key' => $subject, 'unit' => $subject ? 'clases' : 'jornadas',
                'label' => $row->subject_name ?? 'Jornada escolar', 'student' => $row->last_name.', '.$row->first_name,
                'total' => 0, 'pending' => 0, 'registered' => 0, 'absences' => 0, 'excused' => 0, 'absent' => 0, 'late' => 0,
            ];
            $item = &$items[$key];
            $item['total'] += $quantity;
            $item['pending'] += $quantity * (int) ($row->effective === 'pending');
            $item['registered'] += $quantity * (int) ($row->effective !== 'pending');
            $item['absences'] += $quantity * (int) in_array($row->effective, $stateLists->get($row->period_id, []), true);
            foreach (['excused', 'absent', 'late'] as $state) {
                $item[$state] += $quantity * (int) ($row->effective === $state);
            }
            unset($item);
        }

        return array_map(function (array $item): array {
            $complete = $item['registered'] > 0 && $item['pending'] === 0;

            return $item + ['complete' => $complete, 'percentage' => $complete ? round(100 * ($item['registered'] - $item['absences']) / $item['registered'], 1) : null];
        }, $items);
    }

    public function context(array $periodIds, array $enrollmentIds): array
    {
        $rules = $this->rules($periodIds);
        if (! $rules->contains(fn ($rule): bool => $rule->source !== 'manual')) {
            return ['rules' => $rules, 'items' => [], 'adjustments' => collect()];
        }
        $rows = $this->aggregate($this->marks($periodIds)->whereIntegerInRaw('mark.enrollment_id', $enrollmentIds));
        $items = $this->indicators($rows, $rules, true);
        $adjustments = DB::table('attendance_adjustments')->whereIntegerInRaw('period_id', $periodIds)
            ->whereIntegerInRaw('enrollment_id', $enrollmentIds)->get()
            ->keyBy(fn ($row): string => "{$row->enrollment_id}:{$row->period_id}:{$row->subject_key}");

        return compact('rules', 'items', 'adjustments');
    }

    public function count(array $context, int $enrollmentId, int $periodId, int $subjectKey, ?int $manual): ?int
    {
        $source = $context['rules']->get($periodId)?->source ?? 'manual';
        if ($source === 'manual') {
            return $manual;
        }
        if (($source === 'daily') !== ($subjectKey === 0)) {
            return null;
        }
        $key = "{$enrollmentId}:{$periodId}:{$subjectKey}";
        $item = $context['items'][$key] ?? null;
        if (! ($item['complete'] ?? false)) {
            return null;
        }
        $value = $item['absences'] + ($context['adjustments']->get($key)?->delta ?? 0);

        return $value >= 0 ? $value : null;
    }
}
