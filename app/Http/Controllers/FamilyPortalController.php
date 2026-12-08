<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Services\AttendanceRegister;
use App\Services\AttendanceSummary;
use App\Services\AuditOperation;
use App\Services\FamilyPortal;
use App\Services\Timetable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class FamilyPortalController extends Controller
{
    public function __construct(private readonly FamilyPortal $portal) {}

    public function index(Request $request)
    {
        $students = $this->portal->students($request->user());

        return $students->isEmpty() ? view('ie.family-empty') : redirect()->route('family.show', $students->first()->id);
    }

    public function show(Request $request, int $student, string $tab = 'overview')
    {
        $user = $request->user();
        $permissions = $this->portal->permissions($user, $student);
        abort_unless(in_array($tab, ['overview', 'notifications'], true) || in_array($tab, $permissions, true), 404);
        $student = Student::findOrFail($student);
        $students = $this->portal->students($user);
        $enrollments = $this->portal->enrollments($student->id, $permissions);
        $current = $enrollments->first();
        $period = $current?->academicYear->periods->firstWhere('is_active', 1);
        $publications = ($tab === 'grades' || $tab === 'reports' || $tab === 'overview')
            && (in_array('grades', $permissions, true) || in_array('reports', $permissions, true))
            ? $this->portal->publications($enrollments)->paginate(12) : collect();
        $attendanceNotes = collect();
        if ($tab === 'attendance' && in_array('observations', $permissions, true)) {
            $attendanceNotes = $this->portal->publications($enrollments)->limit(12)->get()->flatMap(fn ($release) => json_decode($release->academic_data, true, flags: JSON_THROW_ON_ERROR)['attendance_observations'] ?? []);
        }
        $attendance = $proofs = $notices = $schedule = $announcements = collect();
        if (in_array($tab, ['attendance', 'overview'], true) && in_array('attendance', $permissions, true) && $current) {
            $summary = app(AttendanceSummary::class);
            $periodIds = $period ? [$period->id] : $current->academicYear->periods->modelKeys();
            $attendance = collect($summary->indicators($summary->aggregate($summary->marks($periodIds)->where('mark.enrollment_id', $current->id)), $summary->rules($periodIds)));
            if ($tab === 'attendance') {
                $proofs = DB::table('attendance_justifications')->where('enrollment_id', $current->id)->latest('id')
                    ->limit(40)->get(['starts_on', 'ends_on', 'status']);
            }
        }
        if ($tab === 'schedule' && $current && $current->status === 'active' && $current->academicYear->is_current) {
            $intervals = DB::table('enrollment_group_dates')->where('enrollment_id', $current->id)->where('group_id', $current->group_id)
                ->get(['starts_on', 'ends_before']);
            $schedule = collect(range(0, 6))->mapWithKeys(function (int $offset) use ($current, $intervals): array {
                $day = today()->addDays($offset)->toDateString();
                $belongs = $intervals->contains(fn ($item) => $item->starts_on <= $day && ($item->ends_before === null || $item->ends_before > $day));

                return [$day => $belongs ? app(Timetable::class)->occurrences($current->group, $day) : collect()];
            });
            $rooms = DB::table('school_rooms')->where('academic_year_id', $current->academic_year_id)->pluck('name', 'id');
        }
        if ($tab === 'notifications' || $tab === 'overview') {
            $notices = $this->portal->notifications($user, $student, $permissions, $enrollments, $current);
        }
        if ($tab === 'announcements') {
            $announcements = $this->portal->announcements($user, $student, $current)->paginate(20);
            $readAnnouncements = DB::table('portal_notice_reads')->where('user_id', $user->id)
                ->whereIn('notice', $announcements->getCollection()->map(fn ($item) => 'announcement-'.$item->id))->pluck('notice')->flip();
        }

        return view('ie.family-portal', compact('student', 'students', 'permissions', 'tab', 'enrollments', 'current', 'period',
            'publications', 'attendance', 'attendanceNotes', 'proofs', 'notices', 'schedule', 'announcements') + ['rooms' => $rooms ?? collect(), 'readAnnouncements' => $readAnnouncements ?? collect()]);
    }

    public function download(Request $request, int $student, int $publication)
    {
        $permissions = $this->portal->permissions($request->user(), $student);
        abort_unless(in_array('reports', $permissions, true), 404);
        $enrollments = $this->portal->enrollments($student, $permissions);
        $row = DB::table('portal_publications')->whereIn('enrollment_id', $enrollments->modelKeys())
            ->whereNull('withdrawn_at')->whereNotNull('pdf_encoded')->find($publication);
        abort_unless($row, 404);

        return response(base64_decode($row->pdf_encoded, true), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="boletin-'.$publication.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function read(Request $request, int $student)
    {
        $notice = $request->validate(['notice' => 'required|string|max:100'])['notice'];
        $user = $request->user();
        $permissions = $this->portal->permissions($user, $student);
        $enrollments = $this->portal->enrollments($student, $permissions);
        $selected = Student::findOrFail($student);
        if (preg_match('/^announcement-([1-9][0-9]*)$/D', $notice, $match)) {
            abort_unless(in_array('announcements', $permissions, true)
                && $this->portal->announcements($user, $selected, $enrollments->first())->where('notice.id', $match[1])->exists(), 404);
        } else {
            abort_unless($this->portal->notifications($user, $selected, $permissions, $enrollments, $enrollments->first())->has($notice), 404);
        }
        DB::table('portal_notice_reads')->insertOrIgnore(['user_id' => $user->id, 'student_id' => $student, 'notice' => $notice, 'read_at' => now()]);

        return back()->with('status', 'Notificación marcada como leída.');
    }

    public function justify(Request $request, int $student)
    {
        $user = $request->user();
        $permissions = $this->portal->permissions($user, $student);
        abort_unless(in_array('attendance', $permissions, true) && in_array('justify', $permissions, true), 404);
        $data = $request->validate([
            'period_id' => 'required|integer', 'starts_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on|before_or_equal:today', 'reason' => 'required|string|max:2000',
            'evidence' => 'nullable|file|max:5120|mimetypes:application/pdf,image/jpeg,image/png|extensions:pdf,jpg,jpeg,png',
        ]);
        $path = null;
        try {
            AuditOperation::run($user, null, 1, function () use ($request, $user, $student, $data, &$path): void {
                $allowed = $this->portal->permissions($user, $student);
                abort_unless(in_array('attendance', $allowed, true) && in_array('justify', $allowed, true), 404);
                $enrollment = $this->portal->enrollments($student, $allowed)->first();
                abort_unless($enrollment && $enrollment->status === 'active' && $enrollment->academicYear->is_current, 403);
                $period = $enrollment->academicYear->periods()->findOrFail($data['period_id']);
                $register = app(AttendanceRegister::class);
                abort_unless($register->writable($period), 403);
                $register->window($period, $data['starts_on'], $data['ends_on']);
                if (! $this->membership($enrollment->id, $enrollment->group_id, $data['starts_on'], $data['ends_on'])) {
                    throw ValidationException::withMessages(['starts_on' => 'Las fechas deben corresponder a la matrícula y grupo autorizados.']);
                }
                $key = ['enrollment_id' => $enrollment->id, 'group_id' => $enrollment->group_id, 'period_id' => $period->id,
                    'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on']];
                if (DB::table('attendance_justifications')->where($key)->whereIn('status', ['pending', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['starts_on' => 'Ya existe una solicitud vigente para este intervalo.']);
                }
                if ($request->hasFile('evidence')) {
                    $file = $request->file('evidence');
                    $path = $file->storeAs('attendance-evidence', Str::uuid().'.'.$file->extension(), 'local');
                    abort_unless(is_string($path), 500);
                }
                $id = DB::table('attendance_justifications')->insertGetId($key + ['reason' => $data['reason'], 'attachment' => $path,
                    'submitted_by' => $user->id, 'submitted_at' => now(), 'status' => 'pending']);
                AuditOperation::record('attendance_justifications', $id, 'create', null, $key + ['status' => 'pending'], $enrollment->academicYear, $enrollment->group, $period);
            });
        } catch (Throwable $exception) {
            if (is_string($path)) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return back()->with('status', 'Solicitud enviada. Queda pendiente de revisión.');
    }

    private function membership(int $enrollment, int $group, string $start, string $end): bool
    {
        return DB::table('enrollment_group_dates')->where('enrollment_id', $enrollment)->where('group_id', $group)->where('starts_on', '<=', $start)
            ->where(fn ($query) => $query->whereNull('ends_before')->orWhere('ends_before', '>', $end))->exists();
    }

    public function profile(Request $request)
    {
        return view('ie.family-profile', ['user' => $request->user()]);
    }

    public function password(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|current_password',
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(12), 'max:72']]);
        $user = $request->user();
        $epoch = (int) $user->portal_epoch;
        $changed = DB::table('users')->where('id', $user->id)->where('portal_epoch', $epoch)->where('is_active', true)->increment('portal_epoch', 1, [
            'password' => Hash::make($data['password']), 'portal_password_required' => false, 'remember_token' => Str::random(60),
        ]);
        abort_unless($changed === 1, 409);
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        Auth::setUser($user->fresh());
        $request->session()->regenerate();
        $request->session()->put('portal_epoch', $epoch + 1);

        return redirect()->route('family.index')->with('status', 'Contraseña actualizada.');
    }
}
