<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Period;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceRegister
{
    public const STATES = [
        'present' => 'Presente',
        'absent' => 'Ausente sin justificación',
        'excused' => 'Ausente con justificación',
        'late' => 'Llegada tarde',
        'early' => 'Retiro anticipado',
        'leave' => 'Permiso autorizado',
        'pending' => 'Pendiente de registro',
    ];

    public const SOURCES = ['manual' => 'Fallas manuales', 'daily' => 'Jornadas', 'class' => 'Clases'];

    public function allowedSubjects(User $user, Group $group): ?array
    {
        $teacherId = $user->role === 'teacher' ? $user->teacher?->id : null;
        if ($user->role === 'admin' || ($teacherId !== null && $group->director_teacher_id === $teacherId)) {
            return null;
        }

        return $teacherId === null ? [] : $group->assignments()->where('teacher_id', $teacherId)->pluck('subject_id')->all();
    }

    public function canWrite(User $user, Group $group, ?int $subjectId): bool
    {
        if ($user->role === 'admin') {
            return true;
        }
        $teacherId = $user->teacher?->id;
        if ($teacherId === null) {
            return false;
        }
        if ($subjectId === null) {
            return $group->director_teacher_id === $teacherId;
        }

        return $group->assignments()->where('teacher_id', $teacherId)->where('subject_id', $subjectId)->exists();
    }

    public function authorizeRead(User $user, Group $group, ?int $subjectId = null, bool $wholeGroup = false): void
    {
        $allowed = $this->allowedSubjects($user, $group);
        abort_unless($allowed === null || ($wholeGroup ? $allowed !== [] : in_array($subjectId, $allowed, true)), 403);
    }

    public function roster(Group $group, string $day): Collection
    {
        return DB::table('enrollment_group_dates as history')
            ->join('enrollments', 'enrollments.id', '=', 'history.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->where('history.group_id', $group->id)->where('history.starts_on', '<=', $day)
            ->where(fn ($query) => $query->whereNull('history.ends_before')->orWhere('history.ends_before', '>', $day))
            ->orderBy('students.last_name')->orderBy('students.first_name')
            ->get(['enrollments.id', 'students.first_name', 'students.last_name', 'students.id as student_id']);
    }

    public function rule(int $periodId): ?object
    {
        return DB::table('attendance_period_rules')->where('period_id', $periodId)->first();
    }

    public function configurable(Period $period): bool
    {
        return $period->academicYear->allowsEditing() && ($period->is_active || $period->consolidated_at === null);
    }

    public function writable(Period $period, ?string $day = null): bool
    {
        if (! $period->is_active || ! $period->academicYear->allowsEditing()) {
            return false;
        }

        return $day === null || ! DB::table('attendance_non_school_days')->where('period_id', $period->id)->where('day', $day)->exists();
    }

    public function window(Period $period, string $from, string $to): object
    {
        $rule = $this->rule($period->id);
        if ($rule === null || $from < $rule->starts_on || $to > $rule->ends_on) {
            throw ValidationException::withMessages(['day' => 'La fecha debe pertenecer al calendario de asistencia de este período.']);
        }

        return $rule;
    }

    public function create(User $actor, Group $group, array $data): int
    {
        return AuditOperation::run($actor, $data['reason'] ?? null, 1, function () use ($actor, $group, $data): int {
            $group = $group->fresh();
            abort_unless($group, 404);
            $subjectId = isset($data['subject_id']) ? (int) $data['subject_id'] : null;
            $occurrence = null;
            $slot = $data['slot'] ?? 1;
            if (isset($data['timetable_entry_id']) || $subjectId !== null) {
                $planned = app(Timetable::class)->occurrences($group, $data['day']);
                if (isset($data['timetable_entry_id'])) {
                    $occurrence = $planned->firstWhere('id', (int) $data['timetable_entry_id']);
                    abort_unless($occurrence && ! $occurrence->cancelled, 422, 'La clase está cancelada o no corresponde a esta fecha.');
                    $subjectId = $occurrence->subject_id;
                    $slot = 1 + $planned->where('subject_id', $subjectId)->values()->search(fn ($row) => $row->id === $occurrence->id);
                } elseif ($planned->contains('subject_id', $subjectId)) {
                    throw ValidationException::withMessages(['subject_id' => 'Selecciona la clase desde el horario publicado.']);
                }
            }
            abort_unless($occurrence ? ($actor->role === 'admin' || $occurrence->responsible_user_id === $actor->id)
                : $this->canWrite($actor, $group, $subjectId), 403);
            $period = $group->academicYear->periods()->findOrFail($data['period_id']);
            $day = $data['day'];
            $rule = $this->window($period, $day, $day);
            abort_unless($this->writable($period, $day), 403, 'El período está cerrado o la fecha no es lectiva.');
            if (! ($subjectId === null ? $rule->daily_enabled : $rule->class_enabled)) {
                throw ValidationException::withMessages(['subject_id' => 'La modalidad no está habilitada para este período.']);
            }
            $key = ['period_id' => $period->id, 'group_id' => $group->id, 'subject_id' => $subjectId, 'day' => $day, 'slot' => $slot];
            $existing = DB::table('attendance_sessions')->where($key)->first();
            if ($existing !== null && $occurrence && $existing->timetable_entry_id !== $occurrence->id) {
                throw ValidationException::withMessages(['day' => 'Ya existe una planilla histórica en ese bloque. Consúltala desde las planillas anteriores.']);
            }
            if ($existing !== null) {
                return $existing->id;
            }
            if ($period->consolidated_at && empty($data['reason'])) {
                throw ValidationException::withMessages(['reason' => 'Justifica la apertura de una sesión en un período previamente consolidado.']);
            }
            $enrollments = $this->roster($group, $day);
            if ($enrollments->isEmpty()) {
                throw ValidationException::withMessages(['day' => 'No hay matrículas verificables para ese grupo y fecha.']);
            }
            $assignment = $subjectId === null || $occurrence ? null : TeachingAssignment::whereBelongsTo($group)->where('subject_id', $subjectId)->with('teacher.user', 'subject')->firstOrFail();
            $responsible = $assignment?->teacher->user ?? $group->directorTeacher?->user ?? $actor;
            $id = DB::table('attendance_sessions')->insertGetId($key + [
                'responsible_user_id' => $occurrence?->responsible_user_id ?? $responsible->id, 'responsible_name' => $occurrence?->responsible_name ?? $responsible->name,
                'subject_name' => $occurrence?->subject_name ?? $assignment?->subject->name,
                'timetable_entry_id' => $occurrence?->id,
            ]);
            foreach ($enrollments->chunk(200) as $chunk) {
                DB::table('attendance_marks')->insert($chunk->map(fn ($row): array => [
                    'attendance_session_id' => $id, 'enrollment_id' => $row->id,
                ])->all());
            }
            AuditOperation::record('attendance_sessions', $id, 'create', null, $key + ['timetable_entry_id' => $occurrence?->id, 'roster_size' => $enrollments->count()],
                $group->academicYear, $group, $period);

            return $id;
        });
    }

    public function canWriteSession(User $actor, Group $group, object $session): bool
    {
        if ($session->timetable_entry_id !== null) {
            return $actor->role === 'admin' || $session->responsible_user_id === $actor->id;
        }

        return $this->canWrite($actor, $group, $session->subject_id);
    }

    public function save(User $actor, object $session, Group $group, array $rows, ?string $reason): array
    {
        return AuditOperation::run($actor, $reason, count($rows), function () use ($actor, $session, $group, $rows, $reason): array {
            $group = $group->fresh();
            abort_unless($group && $this->canWriteSession($actor, $group, $session), 403);
            $period = $group->academicYear->periods()->findOrFail($session->period_id);
            abort_unless($this->writable($period, $session->day), 403, 'El período está cerrado o la fecha no es lectiva.');
            $roster = $this->roster($group, $session->day)->keyBy('id');
            $existing = DB::table('attendance_marks')->where('attendance_session_id', $session->id)
                ->whereIn('enrollment_id', array_keys($rows))->get()->keyBy('enrollment_id');
            $revisions = $before = $after = $changes = [];
            foreach ($rows as $id => $row) {
                $old = $existing->get($id);
                if (! $old || ! $roster->has($id)) {
                    throw ValidationException::withMessages(['rows' => 'Una matrícula no pertenece al grupo en la fecha indicada.']);
                }
                abort_unless((int) $row['revision'] === $old->revision, 409, 'La asistencia cambió en otra planilla. Recarga la página antes de reintentar.');
                $observation = $row['observation'] ?? null;
                $revisions[$id] = $old->revision;
                if ($old->status === $row['status'] && $old->observation === $observation) {
                    continue;
                }
                if (($old->revision > 0 || $period->consolidated_at) && $reason === null) {
                    throw ValidationException::withMessages(['reason' => 'Indica un motivo para corregir la asistencia registrada.']);
                }
                $name = 'Matrícula #'.$id;
                $before[$name] = self::STATES[$old->status].($old->observation === null ? '' : ' · '.$old->observation);
                $after[$name] = self::STATES[$row['status']].($observation === null ? '' : ' · '.$observation);
                $changes[] = [
                    'attendance_session_id' => $session->id, 'enrollment_id' => $id, 'status' => $row['status'],
                    'revision' => ++$revisions[$id], 'observation' => $observation, 'recorded_at' => now(), 'recorded_by' => $actor->id,
                ];
            }
            if ($changes !== []) {
                foreach (array_chunk($changes, 150) as $chunk) {
                    DB::table('attendance_marks')->upsert($chunk, ['attendance_session_id', 'enrollment_id'],
                        ['status', 'revision', 'observation', 'recorded_at', 'recorded_by']);
                }
                AuditOperation::record('attendance_sessions', $session->id, 'update', $before, $after, $group->academicYear, $group, $period);
            }

            return $revisions;
        });
    }
}
