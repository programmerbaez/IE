<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Period;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditOperation;
use App\Services\FamilyPortal;
use App\Services\GroupReport;
use App\Services\Performance;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FamilyAdministrationController extends Controller
{
    public function index(Request $request)
    {
        $section = $request->validate(['section' => ['nullable', Rule::in(['guardians', 'students', 'publication', 'announcements'])]])['section'] ?? 'guardians';
        $term = $request->validate(['q' => 'nullable|string|max:120'])['q'] ?? null;
        $guardians = $students = $users = $announcements = $years = collect();
        if ($section === 'guardians') {
            $guardians = Guardian::with('user')->when($term, fn ($query) => $query->where(fn ($q) => $q->where('first_name', 'like', '%'.$term.'%')
                ->orWhere('last_name', 'like', '%'.$term.'%')->orWhereHas('user', fn ($account) => $account->where('email', 'like', '%'.$term.'%'))))
                ->orderByDesc('id')->paginate(25)->withQueryString();
        } elseif (in_array($section, ['students', 'publication'], true)) {
            $students = Student::when($term, fn ($q) => $q->where(fn ($names) => $names->where('last_name', 'like', '%'.$term.'%')->orWhere('first_name', 'like', '%'.$term.'%')))
                ->orderBy('last_name')->paginate(25)->withQueryString();
        } else {
            $years = AcademicYear::orderByDesc('year')->get();
            $announcements = DB::table('portal_announcements')->latest('id')->paginate(20)->withQueryString();
        }

        return view('ie.family-admin', compact('section', 'guardians', 'students', 'users', 'announcements', 'years', 'term'));
    }

    public function guardian(Guardian $guardian)
    {
        $guardian->load('user');
        $links = DB::table('guardian_authorizations as link')->join('students', 'students.id', '=', 'link.student_id')
            ->where('link.guardian_id', $guardian->id)->latest('link.id')->get(['link.*', 'students.first_name', 'students.last_name']);

        return view('ie.family-guardian', compact('guardian', 'links'));
    }

    public function createGuardian(Request $request)
    {
        $data = $request->validate(['first_name' => 'required|string|max:100', 'last_name' => 'required|string|max:100',
            'document_type' => 'nullable|string|max:15', 'document_number' => 'nullable|string|max:30', 'phone' => 'nullable|string|max:35']);
        $guardian = AuditOperation::run($request->user(), null, 1, function () use ($data) {
            $guardian = Guardian::create($data);
            $this->log('guardians', $guardian->id, 'create', null, ['profile_created' => 1]);

            return $guardian;
        });

        return redirect()->route('family.admin.guardian', $guardian)->with('status', 'Perfil creado. Habilita la cuenta y sus autorizaciones de forma separada.');
    }

    public function link(Request $request, Guardian $guardian)
    {
        $data = $request->validate(['student_id' => 'required|exists:students,id', 'relationship' => 'required|string|max:80',
            'is_primary' => 'required|boolean', 'permissions' => 'required|array', 'permissions.*' => [Rule::in(array_keys(FamilyPortal::PERMISSIONS)), 'distinct'],
            'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on', 'reason' => 'required|string|max:1000']);
        AuditOperation::run($request->user(), $data['reason'], 1, function () use ($request, $guardian, $data): void {
            $overlap = DB::table('guardian_authorizations')->whereNull('revoked_at')->where('student_id', $data['student_id'])
                ->where('starts_on', '<=', $data['ends_on'] ?? '9999-12-31')
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $data['starts_on']));
            if ((clone $overlap)->where('guardian_id', $guardian->id)->exists() || ($data['is_primary'] && $overlap->where('is_primary', true)->exists())) {
                throw ValidationException::withMessages(['student_id' => 'Existe una autorización solapada para este acudiente o un acudiente principal en el mismo intervalo. Revoca primero el permiso anterior si necesitas reemplazarlo.']);
            }
            $record = ['guardian_id' => $guardian->id, 'student_id' => $data['student_id'], 'relationship' => $data['relationship'],
                'is_primary' => $data['is_primary'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null,
                'permissions' => json_encode(array_values($data['permissions']), JSON_THROW_ON_ERROR), 'issued_by' => $request->user()->id];
            $id = DB::table('guardian_authorizations')->insertGetId($record);
            $this->log('guardian_authorizations', $id, 'create', null, $record);
        });

        return back()->with('status', 'Autorización guardada.');
    }

    public function revoke(Request $request, Guardian $guardian, int $authorization)
    {
        $reason = $this->confirmation($request);
        AuditOperation::run($request->user(), $reason, 1, function () use ($guardian, $authorization): void {
            $query = DB::table('guardian_authorizations')->where('id', $authorization)->where('guardian_id', $guardian->id);
            $old = $query->first() ?? abort(404);
            if (! $old->revoked_at) {
                $query->update(['revoked_at' => now()]);
                $this->log('guardian_authorizations', $authorization, 'update', ['authorized' => 1, 'student_id' => $old->student_id], ['authorized' => 0, 'student_id' => $old->student_id]);
            }
        });

        return back()->with('status', 'Autorización revocada.');
    }

    public function student(Student $student)
    {
        $enrollments = $student->enrollments()->with('academicYear.periods', 'group')->get()->sortByDesc('academicYear.year');
        $account = User::find(DB::table('portal_student_accounts')->where('student_id', $student->id)->value('user_id'));
        $publications = DB::table('portal_publications')->whereIn('enrollment_id', $enrollments->modelKeys())->latest('id')
            ->get(['id', 'enrollment_id', 'period_id', 'published_at', 'withdrawn_at']);

        return view('ie.family-admin-student', compact('student', 'enrollments', 'account', 'publications'));
    }

    public function provisionGuardian(Request $request, Guardian $guardian)
    {
        $data = $this->accountRequest($request);

        return $this->issue($request, $data, 'guardian', trim($guardian->first_name.' '.$guardian->last_name), function (User $account) use ($guardian): void {
            abort_if($guardian->fresh()->user_id !== null, 409);
            $guardian->update(['user_id' => $account->id]);
            $this->log('guardians', $guardian->id, 'update', ['user_id' => null], ['user_id' => $account->id]);
        });
    }

    public function provisionStudent(Request $request, Student $student)
    {
        $data = $this->accountRequest($request);

        return $this->issue($request, $data, 'student', $student->first_name.' '.$student->last_name, function (User $account) use ($student): void {
            abort_if(DB::table('portal_student_accounts')->where('student_id', $student->id)->exists(), 409);
            DB::table('portal_student_accounts')->insert(['student_id' => $student->id, 'user_id' => $account->id]);
            $this->log('portal_accounts', $account->id, 'create', null, ['student_id' => $student->id]);
        });
    }

    private function accountRequest(Request $request): array
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }

        return $request->validate(['email' => 'required|email|max:190|unique:users,email', 'confirm' => 'accepted', 'reason' => 'required|string|max:1000']);
    }

    private function issue(Request $request, array $data, string $role, string $name, callable $attach)
    {
        $password = Str::password(24);
        $account = AuditOperation::run($request->user(), $data['reason'], 1, function () use ($data, $role, $name, $attach, $password): User {
            $account = User::forceCreate(['name' => $name, 'email' => $data['email'], 'password' => $password, 'role' => $role,
                'is_active' => true, 'portal_password_required' => true]);
            $attach($account);

            return $account;
        });

        return $this->credential($account, $password);
    }

    public function account(Request $request, User $account)
    {
        abort_unless($account->usesFamilyPortal(), 404);
        $reason = $this->confirmation($request);
        $operation = $request->validate(['operation' => ['required', Rule::in(['activate', 'deactivate', 'reset', 'revoke_sessions'])]])['operation'];
        $password = $operation === 'reset' ? Str::password(24) : null;
        AuditOperation::run($request->user(), $reason, 1, function () use ($account, $operation, $password): void {
            $account = $account->fresh();
            abort_unless($account?->usesFamilyPortal(), 404);
            $values = ['remember_token' => Str::random(60)];
            if ($operation === 'activate' || $operation === 'deactivate') {
                $values['is_active'] = $operation === 'activate';
            }
            if ($password !== null) {
                $values['password'] = Hash::make($password);
                $values['portal_password_required'] = true;
            }
            $account->increment('portal_epoch', 1, $values);
            DB::table('password_reset_tokens')->where('email', $account->email)->delete();
            $this->log('portal_accounts', $account->id, 'update', null, ['operation' => $operation]);
        });

        return $password !== null ? $this->credential($account, $password) : back()->with('status', 'Cuenta actualizada.');
    }

    private function credential(User $account, string $password)
    {
        return response()->view('ie.family-credential', compact('account', 'password'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request, Enrollment $enrollment, Period $period)
    {
        $data = $request->validate(['confirm' => 'accepted', 'observations' => 'nullable|boolean', 'pdf' => 'nullable|boolean']);
        AuditOperation::run($request->user(), null, 1, function () use ($request, $enrollment, $period, $data): void {
            $period = $period->fresh();
            $enrollment = $enrollment->fresh(['group', 'academicYear']);
            abort_unless($period && $enrollment && $enrollment->academic_year_id === $period->academic_year_id, 404);
            if ($period->is_active || $period->consolidated_at === null) {
                throw ValidationException::withMessages(['period' => 'Solo se pueden publicar resultados de un período cerrado y consolidado.']);
            }
            $report = app(GroupReport::class)->prepare($enrollment->group, $period, $enrollment->id);
            $individual = $report['reports']->get($enrollment->id);
            abort_unless($individual, 404);
            $observations = (bool) ($data['observations'] ?? false);
            $subjects = $report['subjects']->map(function ($subject) use ($individual, $period, $report, $observations): array {
                $score = $individual['scores']->get($subject->subject_id)?->get($period->id);

                return ['name' => $subject->subject_name, 'score' => $score?->numeric_score,
                    'performance' => $score ? Performance::label($score->numeric_score, $report['policy']['scale'] ?? null) : null,
                    'absences' => $individual['absence_by_subject'][$subject->subject_id] ?? null, 'observation' => $observations ? $score?->observation : null];
            })->values()->all();
            $annual = $period->number === 4 && $enrollment->academicYear->finalized_at ? $report['annual']->get($enrollment->id) : null;
            $payload = ['subjects' => $subjects, 'average' => $individual['average'], 'complete' => $individual['complete'],
                'year' => $enrollment->academicYear->year, 'group' => $enrollment->group->code, 'daily_absences' => $individual['daily_absences'],
                'behavior' => $individual['directorNote']?->behavior_score,
                'observation' => $observations ? $individual['directorNote']?->general_observation : null,
                'annual' => $annual ? ['outcome' => $annual['outcome'], 'average' => $annual['snapshot']['average'],
                    'subjects' => collect($annual['snapshot']['subjects'])->map(fn ($item) => [
                        'name' => $item['subject_name'], 'original' => $item['original'], 'final' => $item['final'],
                        'recovery' => ($item['applied_recovery_id'] ?? null) !== null,
                    ])->values()->all()] : null];
            $payload['attendance_observations'] = $observations ? DB::table('attendance_marks as mark')
                ->join('attendance_sessions as session', 'session.id', '=', 'mark.attendance_session_id')
                ->where('mark.enrollment_id', $enrollment->id)->where('session.period_id', $period->id)->whereNotNull('mark.observation')
                ->whereNotExists(DB::table('attendance_non_school_days as day_off')->selectRaw('1')
                    ->whereColumn('day_off.period_id', 'session.period_id')->whereColumn('day_off.day', 'session.day'))
                ->orderBy('session.day')->orderBy('mark.id')->get(['session.day', 'session.subject_name', 'mark.observation'])->all() : [];
            $pdf = null;
            if ($data['pdf'] ?? false) {
                $report['reports'] = collect([$enrollment->id => $individual]);
                $report['annual'] = $annual ? collect([$enrollment->id => $annual]) : collect();
                $report['periods'] = $report['periods']->where('id', $period->id);
                $report['familyCopy'] = true;
                $pdf = base64_encode(Pdf::loadView('ie.report', $report)->setPaper('letter')->output());
            }
            $key = ['enrollment_id' => $enrollment->id, 'period_id' => $period->id];
            $previous = DB::table('portal_publications')->where($key)->whereNull('withdrawn_at')->first(['id', 'academic_data'])
                ?? null;
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
            if ($previous && $previous->academic_data === $encoded && ((bool) ($data['pdf'] ?? false) === DB::table('portal_publications')->where('id', $previous->id)->whereNotNull('pdf_encoded')->exists())) {
                return;
            }
            DB::table('portal_publications')->where($key)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
            $id = DB::table('portal_publications')->insertGetId($key + ['published_by' => $request->user()->id,
                'published_at' => now(), 'academic_data' => $encoded, 'pdf_encoded' => $pdf]);
            AuditOperation::record('portal_publications', $id, 'publish', $previous ? ['supersedes' => $previous->id] : null,
                $key + ['pdf' => (int) ($pdf !== null)], $enrollment->academicYear, $enrollment->group, $period);
        });

        return back()->with('status', 'Resultados publicados.');
    }

    public function withdraw(Request $request, int $publication)
    {
        $reason = $this->confirmation($request);
        AuditOperation::run($request->user(), $reason, 1, function () use ($publication): void {
            $entry = DB::table('portal_publications')->find($publication) ?? abort(404);
            if ($entry->withdrawn_at === null) {
                DB::table('portal_publications')->where('id', $publication)->update(['withdrawn_at' => now()]);
                $enrollment = Enrollment::with('group', 'academicYear')->findOrFail($entry->enrollment_id);
                AuditOperation::record('portal_publications', $publication, 'update', ['visible' => 1], ['visible' => 0],
                    $enrollment->academicYear, $enrollment->group, Period::findOrFail($entry->period_id));
            }
        });

        return back()->with('status', 'Publicación retirada.');
    }

    public function announce(Request $request)
    {
        $data = $request->validate(['audience' => ['required', Rule::in(['all', 'grade', 'group', 'student', 'users'])],
            'title' => 'required|string|max:160', 'body' => 'required|string|max:5000', 'target_id' => 'nullable|integer|min:1', 'academic_year_id' => 'nullable|exists:academic_years,id',
            'recipients' => 'nullable|string|max:2000', 'expires_at' => 'nullable|date_format:Y-m-d|after_or_equal:today', 'confirm' => 'accepted']);
        AuditOperation::run($request->user(), null, 1, function () use ($request, $data): void {
            $audience = $data['audience'];
            $target = $data['target_id'] ?? null;
            $year = $data['academic_year_id'] ?? null;
            $valid = match ($audience) {
                'grade' => $year && DB::table('groups')->where('academic_year_id', $year)->where('grade_id', $target)->exists(),
                'group' => DB::table('groups')->where('id', $target)->exists(),
                'student' => Student::whereKey($target)->exists(),
                default => true,
            };
            $ids = [];
            if ($audience === 'users') {
                $tokens = preg_split('/[,\s]+/', trim($data['recipients'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                $ids = User::whereIn('email', $tokens)->whereIn('role', ['student', 'guardian'])->pluck('id')->all();
                $valid = $tokens !== [] && count(array_unique($tokens)) === count($ids);
            }
            if (! $valid) {
                throw ValidationException::withMessages(['target_id' => 'Verifica el destinatario, el año o los correos de cuentas ya habilitadas.']);
            }
            $id = DB::table('portal_announcements')->insertGetId(['academic_year_id' => $audience === 'grade' ? $year : null,
                'audience' => $audience, 'target_id' => in_array($audience, ['grade', 'group', 'student'], true) ? $target : null,
                'title' => $data['title'], 'body' => $data['body'], 'author_id' => $request->user()->id, 'author_name' => $request->user()->name,
                'published_at' => now(), 'expires_at' => isset($data['expires_at']) ? $data['expires_at'].' 23:59:59' : null]);
            if ($ids) {
                DB::table('portal_announcement_recipients')->insert(array_map(fn ($user) => ['announcement_id' => $id, 'user_id' => $user], $ids));
            }
            $this->log('portal_announcements', $id, 'publish', null, ['audience' => $audience, 'target_id' => $target]);
        });

        return back()->with('status', 'Comunicado publicado.');
    }

    private function confirmation(Request $request): string
    {
        return $request->validate(['confirm' => 'accepted', 'reason' => 'required|string|max:1000'])['reason'];
    }

    private function log(string $entity, int $id, string $action, ?array $before, array $after): void
    {
        $year = AcademicYear::orderByDesc('is_current')->orderByDesc('year')->first();
        AuditOperation::record($entity, $id, $action, $before, $after, $year);
    }
}
