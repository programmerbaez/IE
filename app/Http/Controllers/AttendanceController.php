<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Services\AttendanceRegister;
use App\Services\AttendanceSummary;
use App\Services\SpreadsheetCsv;
use App\Services\Timetable;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceRegister $register, private readonly AttendanceSummary $summary) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $groups = Group::with('academicYear')->when($user->role !== 'admin', function ($query) use ($user): void {
            $teacher = $user->teacher?->id ?? 0;
            $query->where(fn ($query) => $query->where('director_teacher_id', $teacher)
                ->orWhereHas('assignments', fn ($assignments) => $assignments->where('teacher_id', $teacher)));
        })->orderByDesc('academic_year_id')->orderByRaw('CAST(code AS INTEGER)')->paginate(30);

        return view('ie.attendance-index', compact('groups'));
    }

    public function group(Request $request, Group $group): View
    {
        $user = $request->user();
        $day = $request->validate(['day' => 'nullable|date_format:Y-m-d|before_or_equal:today'])['day'] ?? today()->toDateString();
        $planned = app(Timetable::class)->occurrences($group, $day)->filter(fn ($item) => $user->role === 'admin'
            || $item->responsible_user_id === $user->id || $item->teacher_id === $user->teacher?->id
            || $group->director_teacher_id === ($user->teacher?->id ?? 0));
        $ownHistory = DB::table('attendance_sessions')->where('group_id', $group->id)->whereNotNull('timetable_entry_id')->where('responsible_user_id', $user->id);
        if ($planned->isEmpty() && ! $ownHistory->exists()) {
            $this->register->authorizeRead($user, $group, wholeGroup: true);
        }
        $allowed = $this->register->allowedSubjects($user, $group);
        $canDaily = $this->register->canWrite($user, $group, null);
        $periods = $group->academicYear->periods()->orderBy('number')->get();
        $rules = $this->summary->rules($periods->modelKeys());
        $assignments = $group->assignments()->with('subject')->when($user->role !== 'admin', fn ($query) => $query->where('teacher_id', $user->teacher?->id ?? 0))->get();
        $sessions = DB::table('attendance_sessions as session')->where('session.group_id', $group->id)
            ->when($allowed !== null, fn ($query) => $query->where(fn ($scope) => $scope->whereIn('session.subject_id', $allowed)->orWhere(fn ($q) => $q->whereNotNull('session.timetable_entry_id')->where('session.responsible_user_id', $user->id))))
            ->join('periods as period', 'period.id', '=', 'session.period_id')
            ->orderByDesc('session.day')->orderByDesc('session.slot')->orderByDesc('session.id')
            ->paginate(25, ['session.*', 'period.name as period_name']);

        return view('ie.attendance-group', compact('group', 'periods', 'rules', 'canDaily', 'assignments', 'sessions', 'planned', 'day'));
    }

    public function start(Request $request, Group $group): RedirectResponse
    {
        $data = $request->validate([
            'period_id' => ['required', 'integer'], 'subject_id' => ['nullable', 'integer', 'min:1'],
            'day' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'slot' => ['required_without:timetable_entry_id', 'integer', 'between:1,24'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'timetable_entry_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $id = $this->register->create($request->user(), $group, $data);

        return redirect()->route('attendance.sheet', [$group, $id]);
    }

    public function sheet(Request $request, Group $group, int $session): View
    {
        $session = $this->session($request, $group, $session);
        $period = $group->academicYear->periods()->findOrFail($session->period_id);
        $editable = $this->register->canWriteSession($request->user(), $group, $session) && $this->register->writable($period, $session->day);
        $marks = DB::table('attendance_marks as mark')->where('mark.attendance_session_id', $session->id)
            ->join('enrollments as enrollment', 'enrollment.id', '=', 'mark.enrollment_id')
            ->join('students as student', 'student.id', '=', 'enrollment.student_id')
            ->orderBy('student.last_name')->orderBy('student.first_name')
            ->get(['mark.*', 'student.last_name', 'student.first_name']);

        return view('ie.attendance-sheet', compact('group', 'session', 'period', 'editable', 'marks'));
    }

    public function save(Request $request, Group $group, int $session): JsonResponse
    {
        $session = $this->session($request, $group, $session);
        abort_unless($this->register->canWriteSession($request->user(), $group, $session), 403);
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1'], 'rows.*' => ['required', 'array:status,observation,revision'],
            'rows.*.status' => ['required', Rule::in(array_keys(AttendanceRegister::STATES))],
            'rows.*.observation' => ['nullable', 'string', 'max:1000'],
            'rows.*.revision' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $revisions = $this->register->save($request->user(), $session, $group, $data['rows'], $data['reason'] ?? null);

        return response()->json(['message' => count($data['rows']) === 1 ? 'Asistencia guardada.' : 'Asistencia del lote guardada.', 'revisions' => $revisions]);
    }

    private function session(Request $request, Group $group, int $session): object
    {
        $record = DB::table('attendance_sessions')->where('group_id', $group->id)->find($session);
        abort_unless($record, 404);
        if (! $this->register->canWriteSession($request->user(), $group, $record)) {
            $this->register->authorizeRead($request->user(), $group, $record->subject_id);
        }

        return $record;
    }

    public function report(Request $request, Group $group): View
    {
        return view('ie.attendance-report', $this->reportData($request, $group));
    }

    public function pdf(Request $request, Group $group): Response
    {
        return Pdf::loadView('ie.attendance-pdf', $this->reportData($request, $group))
            ->setPaper('letter', 'landscape')->download("asistencia-{$group->code}.pdf");
    }

    public function csv(Request $request, Group $group): StreamedResponse
    {
        $data = $this->reportData($request, $group);

        return SpreadsheetCsv::download("asistencia-{$group->code}.csv", function ($output) use ($data): void {
            SpreadsheetCsv::row($output, ['Estudiante', 'Unidad', 'Modalidad o materia', 'Programadas', 'Registradas', 'Pendientes', 'Fallas', 'Fallas oficiales de la matrícula', 'Justificadas', 'Sin justificar', 'Llegadas tarde', 'Porcentaje', 'Alerta']);
            foreach ($data['items'] as $item) {
                SpreadsheetCsv::row($output, [$item['student'], $item['unit'], $item['label'], $item['total'], $item['registered'], $item['pending'],
                    $item['complete'] ? $item['absences'] : null, $item['official'], $item['excused'], $item['absent'], $item['late'],
                    $item['percentage'], $item['alert'] ? 'Recurrente' : '']);
            }
        });
    }

    private function reportData(Request $request, Group $group): array
    {
        $user = $request->user();
        $this->register->authorizeRead($user, $group, wholeGroup: true);
        $allowed = $this->register->allowedSubjects($user, $group);
        $filters = array_filter($request->validate([
            'period_id' => ['nullable', 'integer', 'min:1'], 'day' => ['nullable', 'date_format:Y-m-d'],
            'enrollment_id' => ['nullable', 'integer', 'min:1'], 'recurrent' => ['nullable', 'boolean'],
        ]), fn ($value): bool => $value !== null && $value !== '');
        $periods = $group->academicYear->periods()->orderBy('number')->get();
        $period = isset($filters['period_id']) ? $periods->findOrFail($filters['period_id']) : null;
        $ids = $period ? [$period->id] : $periods->modelKeys();
        $rules = $this->summary->rules($ids);
        $query = $this->summary->marks($ids)->where('session.group_id', $group->id)
            ->when($allowed !== null, fn ($query) => $query->whereIn('session.subject_id', $allowed));
        $students = (clone $query)->reorder()->select(['mark.enrollment_id', 'student.last_name', 'student.first_name'])->distinct()->get()
            ->unique('enrollment_id')->sortBy(fn ($row): string => $row->last_name.' '.$row->first_name, SORT_NATURAL | SORT_FLAG_CASE);
        if (isset($filters['enrollment_id'])) {
            $query->where('mark.enrollment_id', $filters['enrollment_id']);
        }
        if (isset($filters['day'])) {
            $query->where('session.day', $filters['day']);
        }
        $rows = $this->summary->aggregate(clone $query);
        $items = $this->summary->indicators($rows, $rules);
        $periodRule = $period ? $rules->get($period->id) : null;
        $threshold = $periodRule?->alert_threshold;
        $fullPeriod = $period !== null && ! isset($filters['day']);
        $byUnit = collect($items)->groupBy(fn (array $item): string => $item['enrollment_id'].':'.$item['unit']);
        $officialContext = $user->role === 'admin' && $fullPeriod && $periodRule && $periodRule->source !== 'manual'
            ? $this->summary->context([$period->id], $students->pluck('enrollment_id')->all())
            : null;
        $items = array_map(function (array $item) use ($byUnit, $officialContext, $period, $fullPeriod, $threshold): array {
            $unit = $byUnit->get($item['enrollment_id'].':'.$item['unit']);
            $alert = $fullPeriod && $threshold !== null && $unit->every(fn (array $bucket): bool => $bucket['complete'])
                && $unit->sum('absences') >= $threshold;
            $official = $officialContext === null ? null
                : $this->summary->count($officialContext, $item['enrollment_id'], $period->id, $item['subject_key'], null);

            return $item + ['alert' => $alert, 'official' => $official];
        }, $items);
        if (! empty($filters['recurrent'])) {
            $items = array_filter($items, fn (array $item): bool => $item['alert']);
        }
        $detail = $request->routeIs('attendance.report') && (isset($filters['day']) || isset($filters['enrollment_id']))
            ? $query->orderByDesc('session.day')->orderBy('student.last_name')->orderBy('student.first_name')
                ->orderBy('session.slot')->paginate(40)->withQueryString()
            : null;

        return compact('group', 'periods', 'period', 'students', 'filters', 'items', 'detail');
    }
}
