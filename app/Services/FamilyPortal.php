<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FamilyPortal
{
    public const PERMISSIONS = [
        'grades' => 'Calificaciones publicadas', 'observations' => 'Observaciones académicas publicadas',
        'history' => 'Historial de años anteriores', 'attendance' => 'Asistencia', 'justify' => 'Solicitar justificación',
        'schedule' => 'Horarios publicados', 'reports' => 'Boletines publicados', 'announcements' => 'Comunicados',
    ];

    public function students(User $user): Collection
    {
        if ($user->role === 'student') {
            return DB::table('portal_student_accounts as account')->join('students', 'students.id', '=', 'account.student_id')
                ->where('account.user_id', $user->id)->get(['students.id', 'students.first_name', 'students.last_name'])
                ->map(fn ($row) => (object) ((array) $row + ['permissions' => json_encode(array_keys(self::PERMISSIONS), JSON_THROW_ON_ERROR)]));
        }
        $today = today()->toDateString();

        return DB::table('guardian_authorizations as link')->join('guardians', 'guardians.id', '=', 'link.guardian_id')
            ->join('students', 'students.id', '=', 'link.student_id')->where('guardians.user_id', $user->id)
            ->whereNull('link.revoked_at')->where('link.starts_on', '<=', $today)
            ->where(fn ($query) => $query->whereNull('link.ends_on')->orWhere('link.ends_on', '>=', $today))
            ->orderBy('students.last_name')->orderBy('students.first_name')->get(['students.id', 'students.first_name', 'students.last_name', 'link.permissions']);
    }

    public function permissions(User $user, int $studentId): array
    {
        $student = $this->students($user)->firstWhere('id', $studentId);
        abort_unless($student, 404);

        return json_decode($student->permissions, true, flags: JSON_THROW_ON_ERROR);
    }

    public function enrollments(int $studentId, array $permissions): Collection
    {
        return Enrollment::where('student_id', $studentId)->with(['group.grade', 'academicYear.periods'])
            ->when(! in_array('history', $permissions, true), fn ($query) => $query->whereHas('academicYear', fn ($year) => $year->where('is_current', true)))
            ->get()->sortByDesc(fn ($enrollment) => [$enrollment->academicYear->is_current, $enrollment->academicYear->year]);
    }

    public function publications(Collection $enrollments): Builder
    {
        return DB::table('portal_publications as release')->join('periods', 'periods.id', '=', 'release.period_id')
            ->whereIn('release.enrollment_id', $enrollments->modelKeys())->whereNull('release.withdrawn_at')
            ->select('release.id', 'release.enrollment_id', 'release.period_id', 'release.published_at', 'release.academic_data', 'periods.name as period_name')
            ->selectRaw('release.pdf_encoded IS NOT NULL as has_pdf')->latest('release.id');
    }

    public function announcements(User $user, Student $student, ?Enrollment $enrollment): Builder
    {
        return DB::table('portal_announcements as notice')->where('published_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->where(function ($query) use ($user, $student, $enrollment): void {
                $query->where('audience', 'all')->orWhere(fn ($q) => $q->where('audience', 'student')->where('target_id', $student->id))
                    ->orWhere(fn ($q) => $q->where('audience', 'users')->whereExists(DB::table('portal_announcement_recipients as recipient')
                        ->selectRaw('1')->whereColumn('recipient.announcement_id', 'notice.id')->where('recipient.user_id', $user->id)));
                if ($enrollment && $enrollment->status === 'active' && $enrollment->academicYear->is_current) {
                    $query->orWhere(fn ($q) => $q->where('audience', 'grade')->where('academic_year_id', $enrollment->academic_year_id)->where('target_id', $enrollment->group->grade_id))
                        ->orWhere(fn ($q) => $q->where('audience', 'group')->where('target_id', $enrollment->group_id));
                }
            })->latest('notice.id');
    }

    public function notifications(User $user, Student $student, array $permissions, Collection $enrollments, ?Enrollment $current): Collection
    {
        $items = collect();
        if (in_array('announcements', $permissions, true)) {
            foreach ($this->announcements($user, $student, $current)->limit(40)->get() as $notice) {
                $items->put('announcement-'.$notice->id, ['title' => $notice->title, 'type' => 'Comunicado', 'date' => $notice->published_at]);
            }
        }
        if (in_array('grades', $permissions, true) || in_array('reports', $permissions, true)) {
            foreach ($this->publications($enrollments)->limit(40)->get() as $release) {
                if (in_array('grades', $permissions, true)) {
                    $items->put('grades-'.$release->id, ['title' => 'Calificaciones publicadas · '.$release->period_name, 'type' => 'Calificaciones', 'date' => $release->published_at]);
                }
                if ($release->has_pdf && in_array('reports', $permissions, true)) {
                    $items->put('report-'.$release->id, ['title' => 'Boletín publicado · '.$release->period_name, 'type' => 'Boletín', 'date' => $release->published_at]);
                }
            }
        }
        if (in_array('attendance', $permissions, true) && $enrollments->isNotEmpty()) {
            $periods = $enrollments->flatMap(fn ($item) => $item->academicYear->periods->modelKeys())->unique()->values()->all();
            $days = DB::query()->fromSub(app(AttendanceSummary::class)->marks($periods)
                ->whereIn('mark.enrollment_id', $enrollments->modelKeys())->where('session.day', '>=', today()->subDays(30)->toDateString()), 'records')
                ->where('effective', 'absent')->select('day')->distinct()->orderByDesc('day')->limit(20)->pluck('day');
            foreach ($days as $day) {
                $items->put('absence-'.$day, ['title' => 'Inasistencia sin justificación registrada', 'type' => 'Asistencia', 'date' => $day]);
            }
            foreach (DB::table('attendance_justifications')->whereIn('enrollment_id', $enrollments->modelKeys())
                ->whereNotNull('reviewed_at')->latest('reviewed_at')->limit(20)->get() as $proof) {
                $items->put('proof-'.$proof->id.'-'.$proof->status, ['title' => 'Solicitud de justificación revisada', 'type' => 'Asistencia', 'date' => $proof->reviewed_at]);
            }
        }
        if ($current && $current->status === 'active' && $current->academicYear->is_current && in_array('schedule', $permissions, true)) {
            $versions = DB::table('timetable_versions as version')->where('version.academic_year_id', $current->academic_year_id)
                ->whereNotNull('version.published_at')
                ->where('version.starts_on', '<=', today()->addDays(14)->toDateString())
                ->whereRaw('coalesce(version.ends_override, version.ends_on) >= ?', [today()->toDateString()])
                ->whereExists(DB::table('timetable_entries as entry')->selectRaw('1')->whereColumn('entry.timetable_version_id', 'version.id')
                    ->where('entry.group_id', $current->group_id))
                ->orderByDesc('version.id')->limit(5)->get(['version.id', 'version.published_at']);
            foreach ($versions as $version) {
                $items->put('schedule-version-'.$version->id, ['title' => 'Horario publicado para el grupo', 'type' => 'Horario', 'date' => $version->published_at]);
            }
            $exceptions = DB::table('timetable_exceptions as change')->join('timetable_entries as entry', 'entry.id', '=', 'change.timetable_entry_id')
                ->join('timetable_versions as version', 'version.id', '=', 'entry.timetable_version_id')->where('entry.group_id', $current->group_id)
                ->whereNotNull('version.published_at')->whereColumn('change.day', '>=', 'version.starts_on')
                ->whereRaw('change.day <= coalesce(version.ends_override, version.ends_on)')
                ->whereExists(DB::table('enrollment_group_dates as membership')->selectRaw('1')->where('membership.enrollment_id', $current->id)
                    ->whereColumn('membership.group_id', 'entry.group_id')->whereColumn('membership.starts_on', '<=', 'change.day')
                    ->where(fn ($query) => $query->whereNull('membership.ends_before')->orWhereColumn('membership.ends_before', '>', 'change.day')))
                ->whereBetween('change.day', [today()->subDays(7)->toDateString(), today()->addDays(14)->toDateString()])
                ->orderBy('change.day')->limit(20)->get(['change.*']);
            foreach ($exceptions as $change) {
                $key = 'schedule-'.$change->id.'-'.($change->cancelled ? 'cancel' : $change->teacher_id);
                $items->put($key, ['title' => $change->cancelled ? 'Clase cancelada' : 'Sustitución de docente', 'type' => 'Horario', 'date' => $change->day]);
            }
        }
        $read = DB::table('portal_notice_reads')->where('user_id', $user->id)->where(fn ($query) => $query->where('student_id',$student->id)->orWhere('notice','like','announcement-%'))
            ->whereIn('notice',$items->keys())->pluck('notice')->flip();

        return $items->sortByDesc('date')->map(fn ($item,$key) => $item + ['read' => $read->has($key)]);
    }
}
