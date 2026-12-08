<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Timetable
{
    public const DAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public static function minutes(string $time): int
    {
        [$hours, $minutes] = explode(':', $time);

        return (int) $hours * 60 + (int) $minutes;
    }

    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public function version(AcademicYear $year, int $id): object
    {
        return DB::table('timetable_versions')->where('academic_year_id', $year->id)->find($id) ?? abort(404);
    }

    public function planning(AcademicYear $year, object $version): array
    {
        $assignments = DB::table('teacher_subject_group as a')->join('groups as g', 'g.id', '=', 'a.group_id')
            ->join('subjects as s', 's.id', '=', 'a.subject_id')->join('teachers as t', 't.id', '=', 'a.teacher_id')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->leftJoin('year_subjects as p', fn ($j) => $j->on('p.academic_year_id', '=', 'a.academic_year_id')->on('p.grade_id', '=', 'g.grade_id')->on('p.subject_id', '=', 'a.subject_id'))
            ->where('a.academic_year_id', $year->id)->whereColumn('g.academic_year_id', 'a.academic_year_id')->get(['a.*', 'g.code', 's.name as subject', 'u.name as teacher', 'u.is_active', 'p.weekly_hours'])->keyBy('id');
        $blocks = DB::table('school_blocks as b')->join('school_shifts as s', 's.id', '=', 'b.school_shift_id')
            ->where('s.academic_year_id', $year->id)->get(['b.*', 's.days'])->keyBy('id');
        $rooms = DB::table('school_rooms')->where('academic_year_id', $year->id)->orderBy('name')->get()->keyBy('id');
        $windows = DB::table('school_availability')->where('academic_year_id', $year->id)->get()->groupBy('teacher_id');
        $entries = DB::table('timetable_entries')->where('timetable_version_id', $version->id)->orderBy('starts')->get()->keyBy('id');

        return compact('assignments', 'blocks', 'rooms', 'windows', 'entries');
    }

    public function candidate(object $version, array $data, array $plan): array
    {
        $assignment = $plan['assignments']->get($data['assignment_id']);
        $block = $plan['blocks']->get($data['school_block_id']);
        $room = isset($data['school_room_id']) ? $plan['rooms']->get($data['school_room_id']) : null;
        if (! $assignment || ! $assignment->weekly_hours || ! $assignment->is_active || ! $block || $block->is_break
            || ! in_array((int) $data['weekday'], json_decode($block->days, true), true)
            || (isset($data['school_room_id']) && (! $room || ($room->group_id && $room->group_id !== $assignment->group_id)))) {
            $this->invalid('Comprueba el plan anual, la jornada, el día y las restricciones del aula.');
        }

        return [
            'timetable_version_id' => $version->id, 'assignment_id' => $assignment->id, 'group_id' => $assignment->group_id,
            'teacher_id' => $assignment->teacher_id, 'subject_id' => $assignment->subject_id, 'school_block_id' => $block->id,
            'school_room_id' => $room?->id, 'weekday' => (int) $data['weekday'], 'starts' => $block->starts, 'ends' => $block->ends,
        ];
    }

    public function conflict(array $row, iterable $entries, Collection $windows, ?int $limit = null): ?string
    {
        $allowed = false;
        $hasAvailability = false;
        foreach ($windows->get($row['teacher_id'], []) as $window) {
            $hasAvailability = $hasAvailability || $window->available;
            if ($window->weekday !== $row['weekday']) {
                continue;
            }
            if (! $window->available && $row['starts'] < $window->ends && $window->starts < $row['ends']) {
                return 'El docente tiene una restricción de disponibilidad.';
            }
            $allowed = $allowed || ($window->available && $window->starts <= $row['starts'] && $window->ends >= $row['ends']);
        }
        if ($hasAvailability && ! $allowed) {
            return 'La clase queda fuera de la disponibilidad del docente.';
        }
        $minutes = $row['ends'] - $row['starts'];
        foreach ($entries as $entry) {
            if ($entry->assignment_id === $row['assignment_id']) {
                $minutes += $entry->ends - $entry->starts;
            }
            if ($entry->weekday !== $row['weekday'] || $entry->starts >= $row['ends'] || $row['starts'] >= $entry->ends) {
                continue;
            }
            if ($entry->group_id === $row['group_id']) {
                return 'El grupo ya tiene una clase en ese intervalo.';
            }
            if ($entry->teacher_id === $row['teacher_id']) {
                return 'El docente ya tiene una clase en ese intervalo.';
            }
            if ($row['school_room_id'] !== null && $entry->school_room_id === $row['school_room_id']) {
                return 'El aula ya está ocupada en ese intervalo.';
            }
        }

        return $limit !== null && $minutes > $limit ? 'La clase supera la intensidad semanal del plan.' : null;
    }

    public function unassigned(AcademicYear $year): Collection
    {
        return DB::table('groups as g')->join('year_subjects as p', fn ($join) => $join
            ->on('p.academic_year_id', '=', 'g.academic_year_id')->on('p.grade_id', '=', 'g.grade_id'))
            ->leftJoin('teacher_subject_group as a', fn ($join) => $join->on('a.group_id', '=', 'g.id')->on('a.subject_id', '=', 'p.subject_id')
                ->on('a.academic_year_id', '=', 'g.academic_year_id'))
            ->where('g.academic_year_id', $year->id)->whereNull('a.id')->orderBy('g.code')->orderBy('p.subject_name')
            ->get(['g.id as group_id', 'g.code', 'p.subject_name']);
    }

    public function coverage(object $version, array $plan): Collection
    {
        $minutes = $plan['entries']->groupBy('assignment_id')->map(fn ($rows): int => $rows->sum(fn ($row): int => $row->ends - $row->starts));

        return $plan['assignments']->map(fn ($assignment): array => [
            'assignment' => $assignment, 'target' => $assignment->weekly_hours === null ? null : $assignment->weekly_hours * $version->hour_minutes,
            'scheduled' => $minutes->get($assignment->id, 0),
        ]);
    }

    public function draftConflicts(object $version, array $plan): Collection
    {
        return $plan['entries']->mapWithKeys(function (object $entry) use ($version, $plan): array {
            try {
                $row = $this->candidate($version, (array) $entry, $plan);
            } catch (ValidationException $exception) {
                return [$entry->id => $exception->errors()['schedule'][0]];
            }
            if ($row['teacher_id'] !== $entry->teacher_id || $row['group_id'] !== $entry->group_id || $row['subject_id'] !== $entry->subject_id) {
                return [$entry->id => 'Cambió la asignación. Guarda la clase con los datos actuales.'];
            }
            $limit = $plan['assignments'][$row['assignment_id']]->weekly_hours * $version->hour_minutes;
            $conflict = $this->conflict($row, $plan['entries']->except([$entry->id]), $plan['windows'], $limit);

            return $conflict === null ? [] : [$entry->id => $conflict];
        });
    }

    public function occurrences(Group $group, string $day): Collection
    {
        $date = Carbon::parse($day);

        return $this->onDate($group->academic_year_id, $day, $date->isoWeekday())->where('entry.group_id', $group->id)->get();
    }

    public function onDate(int $yearId, string $day, int $weekday)
    {
        return DB::table('timetable_entries as entry')->join('timetable_versions as version', 'version.id', '=', 'entry.timetable_version_id')
            ->leftJoin('timetable_exceptions as exception', fn ($j) => $j->on('exception.timetable_entry_id', '=', 'entry.id')->where('exception.day', '=', $day))
            ->join('subjects as subject', 'subject.id', '=', 'entry.subject_id')
            ->join('teachers as teacher', fn ($j) => $j->on('teacher.id', '=', DB::raw('COALESCE(exception.teacher_id, entry.teacher_id)')))
            ->join('users as account', 'account.id', '=', 'teacher.user_id')
            ->where('version.academic_year_id', $yearId)->whereNotNull('version.published_at')->where('version.starts_on', '<=', $day)
            ->where('version.ends_on', '>=', $day)->where(fn ($q) => $q->whereNull('version.ends_override')->orWhere('version.ends_override', '>=', $day))
            ->where('entry.weekday', $weekday)->orderBy('entry.starts')
            ->select('entry.*', 'exception.cancelled', 'exception.reason', 'exception.teacher_id as substitute_id',
                'account.id as responsible_user_id', 'account.name as responsible_name', 'subject.name as subject_name')
            ->selectRaw('COALESCE(exception.teacher_id, entry.teacher_id) as effective_teacher_id');
    }

    public function invalid(string $message): never
    {
        throw ValidationException::withMessages(['schedule' => $message]);
    }

    public function canReadGroup(User $user, int $groupId): bool
    {
        return $user->role === 'admin' || Group::whereKey($groupId)->where(fn ($q) => $q
            ->where('director_teacher_id', $user->teacher?->id ?? 0)
            ->orWhereHas('assignments', fn ($a) => $a->where('teacher_id', $user->teacher?->id ?? 0)))->exists();
    }
}
