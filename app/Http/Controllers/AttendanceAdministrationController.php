<?php

namespace App\Http\Controllers;

use App\Models\Enrollment;
use App\Models\Group;
use App\Models\Period;
use App\Services\AttendanceRegister;
use App\Services\AttendanceSummary;
use App\Services\AuditOperation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AttendanceAdministrationController extends Controller
{
    public function __construct(private readonly AttendanceRegister $register, private readonly AttendanceSummary $summary) {}

    public function settings(?Period $period = null): View
    {
        $periods = Period::with('academicYear')->orderByDesc('academic_year_id')->orderBy('number')->get();
        $period = $period?->exists ? $period : ($periods->first(fn (Period $candidate): bool => $candidate->is_active && $candidate->academicYear->is_current) ?? $periods->first());
        $rule = $period ? $this->register->rule($period->id) : null;
        $daysOff = $period ? DB::table('attendance_non_school_days')->where('period_id', $period->id)->orderBy('day')->get() : collect();
        $states = $rule ? json_decode($rule->absence_states, true, flags: JSON_THROW_ON_ERROR) : ['absent'];

        return view('ie.attendance-settings', compact('periods', 'period', 'rule', 'daysOff', 'states'));
    }

    public function configure(Request $request, Period $period): RedirectResponse
    {
        $data = $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'daily_enabled' => ['required', 'boolean'], 'class_enabled' => ['required', 'boolean'],
            'source' => ['required', Rule::in(array_keys(AttendanceRegister::SOURCES))],
            'absence_states' => ['nullable', 'array'], 'absence_states.*' => [Rule::in(array_diff(array_keys(AttendanceRegister::STATES), ['pending', 'present'])), 'distinct'],
            'alert_threshold' => ['nullable', 'integer', 'between:1,9999'], 'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $reason = $data['reason'] ?? null;
        $next = [
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
            'daily_enabled' => (int) $data['daily_enabled'], 'class_enabled' => (int) $data['class_enabled'],
            'source' => $data['source'], 'alert_threshold' => isset($data['alert_threshold']) ? (int) $data['alert_threshold'] : null,
            'absence_states' => json_encode(array_values($data['absence_states'] ?? []), JSON_THROW_ON_ERROR),
        ];
        AuditOperation::run($request->user(), $reason, 1, function () use ($period, $next, $reason): void {
            $period = $period->fresh('academicYear');
            abort_unless($this->register->configurable($period), 403, 'El período ya está cerrado.');
            if ($next['source'] !== 'manual' && ! $next[$next['source'].'_enabled']) {
                throw ValidationException::withMessages(['source' => 'Habilita la modalidad que deseas usar como fuente oficial.']);
            }
            if (DB::table('attendance_period_rules')->where('period_id', '!=', $period->id)
                ->whereIn('period_id', $period->academicYear->periods()->select('id'))
                ->where('starts_on', '<=', $next['ends_on'])->where('ends_on', '>=', $next['starts_on'])->exists()) {
                throw ValidationException::withMessages(['starts_on' => 'Las fechas coinciden con otro período del año.']);
            }
            $sessions = DB::table('attendance_sessions')->where('period_id', $period->id);
            $outside = fn ($query, string $start, string $end) => $query->where(fn ($query) => $query
                ->where($start, '<', $next['starts_on'])->orWhere($end, '>', $next['ends_on']))->exists();
            if ($outside(clone $sessions, 'day', 'day')
                || $outside(DB::table('attendance_justifications')->where('period_id', $period->id), 'starts_on', 'ends_on')
                || $outside(DB::table('attendance_non_school_days')->where('period_id', $period->id), 'day', 'day')
                || (! $next['daily_enabled'] && (clone $sessions)->whereNull('subject_id')->exists())
                || (! $next['class_enabled'] && (clone $sessions)->whereNotNull('subject_id')->exists())) {
                throw ValidationException::withMessages(['starts_on' => 'La configuración dejaría por fuera registros ya existentes.']);
            }
            $previous = (array) $this->register->rule($period->id);
            unset($previous['period_id']);
            if ($previous == $next) {
                return;
            }
            if ((($previous['source'] ?? 'manual') !== $next['source'] || $previous !== [] || $period->consolidated_at) && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Justifica el cambio de criterios o de fuente oficial.']);
            }
            if (($previous['source'] ?? 'manual') !== $next['source']
                && DB::table('attendance_adjustments')->where('period_id', $period->id)->where('delta', '!=', 0)->exists()) {
                throw ValidationException::withMessages(['source' => 'Revierte los ajustes vigentes antes de cambiar la fuente oficial.']);
            }
            DB::table('attendance_period_rules')->updateOrInsert(['period_id' => $period->id], $next);
            AuditOperation::record('attendance_period_rules', $period->id, $previous ? 'update' : 'create', $previous ?: null, $next, $period->academicYear, period: $period);
        });

        return back()->with('status', 'Configuración guardada.');
    }

    public function dayOff(Request $request, Period $period): RedirectResponse
    {
        $data = $request->validate(['day' => ['required', 'date_format:Y-m-d'], 'label' => ['required', 'string', 'max:255'], 'cancel' => ['required', 'boolean']]);
        AuditOperation::run($request->user(), $data['label'], 1, function () use ($period, $data): void {
            $period = $period->fresh('academicYear');
            abort_unless($this->register->configurable($period), 403);
            $this->register->window($period, $data['day'], $data['day']);
            $key = ['period_id' => $period->id, 'day' => $data['day']];
            $old = DB::table('attendance_non_school_days')->where($key)->first();
            if ($data['cancel'] && $old?->label !== $data['label']) {
                DB::table('attendance_non_school_days')->updateOrInsert($key, ['label' => $data['label']]);
            } elseif (! $data['cancel'] && $old) {
                DB::table('attendance_non_school_days')->where('id', $old->id)->delete();
            } else {
                return;
            }
            AuditOperation::record('attendance_non_school_days', $period->id, $data['cancel'] ? 'update' : 'delete',
                $old ? (array) $old : null, $data['cancel'] ? $key + ['label' => $data['label']] : null, $period->academicYear, period: $period);
        });

        return back()->with('status', 'Calendario actualizado.');
    }

    public function justifications(Request $request, Group $group): View
    {
        $this->manageGroup($request, $group);
        $periods = $group->academicYear->periods()->orderBy('number')->get();
        $rules = $this->summary->rules($periods->modelKeys());
        $students = DB::table('enrollment_group_dates as history')->where('history.group_id', $group->id)
            ->join('enrollments', 'enrollments.id', '=', 'history.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->select('enrollments.id', 'students.first_name', 'students.last_name')->distinct()->orderBy('students.last_name')->get();
        $entries = DB::table('attendance_justifications as proof')->where('proof.group_id', $group->id)
            ->join('enrollments', 'enrollments.id', '=', 'proof.enrollment_id')->join('students', 'students.id', '=', 'enrollments.student_id')
            ->latest('proof.id')->paginate(20, ['proof.*', 'students.first_name', 'students.last_name']);
        $assignments = $group->assignments()->with('subject')->get();

        return view('ie.attendance-justifications', compact('group', 'periods', 'rules', 'students', 'entries', 'assignments'));
    }

    public function submitJustification(Request $request, Group $group): RedirectResponse
    {
        $this->manageGroup($request, $group);
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer', 'min:1'], 'period_id' => ['required', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'max:2000'], 'observation' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'max:5120', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png'],
        ]);
        $path = null;
        try {
            AuditOperation::run($request->user(), null, 1, function () use ($request, $group, $data, &$path): void {
                $group = $group->fresh();
                $this->manageGroup($request, $group);
                $period = $group->academicYear->periods()->findOrFail($data['period_id']);
                abort_unless($this->register->writable($period), 403);
                $this->register->window($period, $data['starts_on'], $data['ends_on']);
                $belongs = DB::table('enrollment_group_dates')->where('group_id', $group->id)->where('enrollment_id', $data['enrollment_id'])
                    ->where('starts_on', '<=', $data['starts_on'])
                    ->where(fn ($query) => $query->whereNull('ends_before')->orWhere('ends_before', '>', $data['ends_on']))->exists();
                if (! $belongs) {
                    throw ValidationException::withMessages(['enrollment_id' => 'La matrícula debe pertenecer al grupo durante todo el intervalo.']);
                }
                if ($request->hasFile('evidence')) {
                    $path = $request->file('evidence')->storeAs('attendance-evidence', Str::uuid().'.'.$request->file('evidence')->extension(), 'local');
                    abort_unless(is_string($path), 500, 'No se pudo guardar el adjunto.');
                }
                $id = DB::table('attendance_justifications')->insertGetId([
                    'enrollment_id' => $data['enrollment_id'], 'group_id' => $group->id, 'period_id' => $period->id,
                    'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'reason' => $data['reason'],
                    'observation' => $data['observation'] ?? null, 'submitted_by' => $request->user()->id, 'submitted_at' => now(),
                    'attachment' => $path,
                ]);
                AuditOperation::record('attendance_justifications', $id, 'create', null,
                    ['enrollment_id' => $data['enrollment_id'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'status' => 'pending'],
                    $group->academicYear, $group, $period);
            });
        } catch (Throwable $exception) {
            if (is_string($path)) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return back()->with('status', 'Justificación enviada a revisión.');
    }

    public function review(Request $request, Group $group, int $proof): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])], 'observation' => ['nullable', 'string', 'max:1000']]);
        AuditOperation::run($request->user(), $data['observation'] ?? null, 1, function () use ($request, $group, $proof, $data): void {
            $entry = $this->proof($group, $proof);
            $period = $group->academicYear->periods()->findOrFail($entry->period_id);
            abort_unless($this->register->writable($period), 403);
            $observation = $data['observation'] ?? null;
            if ($entry->status === $data['status'] && $entry->review_observation === $observation) {
                return;
            }
            if (($entry->status !== 'pending' || $period->consolidated_at) && $observation === null) {
                throw ValidationException::withMessages(['observation' => 'Escribe el motivo de esta revisión excepcional.']);
            }
            DB::table('attendance_justifications')->where('id', $entry->id)->update([
                'status' => $data['status'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                'review_observation' => $observation,
            ]);
            AuditOperation::record('attendance_justifications', $entry->id, 'update', ['status' => $entry->status],
                ['status' => $data['status']], $group->academicYear, $group, $period);
        });

        return back()->with('status', 'Revisión guardada.');
    }

    public function attachment(Request $request, Group $group, int $proof): StreamedResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $entry = $this->proof($group, $proof);
        $disk = Storage::disk('local');
        abort_unless($entry->attachment && $disk->exists($entry->attachment), 404);

        return $disk->download($entry->attachment, 'justificacion-'.$entry->id.'.'.pathinfo($entry->attachment, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function adjust(Request $request, Group $group): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer', 'min:1'], 'period_id' => ['required', 'integer', 'min:1'],
            'subject_id' => ['nullable', 'integer', 'min:1'], 'delta' => ['required', 'integer', 'between:-999,999'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        AuditOperation::run($request->user(), $data['reason'], 1, function () use ($group, $data): void {
            $period = $group->academicYear->periods()->findOrFail($data['period_id']);
            abort_unless($this->register->writable($period), 403);
            $enrollment = Enrollment::where('academic_year_id', $group->academic_year_id)
                ->whereIn('id', DB::table('enrollment_group_dates')->where('group_id', $group->id)->select('enrollment_id'))->findOrFail($data['enrollment_id']);
            $subject = (int) ($data['subject_id'] ?? 0);
            $context = $this->summary->context([$period->id], [$enrollment->id]);
            $rule = $context['rules']->get($period->id);
            $item = $context['items']["{$enrollment->id}:{$period->id}:{$subject}"] ?? null;
            $delta = (int) $data['delta'];
            $key = ['enrollment_id' => $enrollment->id, 'period_id' => $period->id, 'subject_key' => $subject];
            $old = DB::table('attendance_adjustments')->where($key)->value('delta') ?? 0;
            if (! $rule || $rule->source === 'manual' || (($rule->source === 'daily') !== ($subject === 0))
                || ($delta !== 0 && (! ($item['complete'] ?? false) || $item['absences'] + $delta < 0))) {
                throw ValidationException::withMessages(['delta' => 'El ajuste requiere un conteo completo de la fuente oficial y un total no negativo.']);
            }
            if ($old !== $delta) {
                DB::table('attendance_adjustments')->updateOrInsert($key, ['delta' => $delta]);
                AuditOperation::record('attendance_adjustments', $enrollment->id, 'update',
                    $key + ['delta' => $old], $key + ['delta' => $delta], $group->academicYear, $group, $period);
            }
        });

        return back()->with('status', 'Ajuste auditado.');
    }

    private function manageGroup(Request $request, Group $group): void
    {
        abort_unless($this->register->canWrite($request->user(), $group, null), 403);
    }

    private function proof(Group $group, int $proof): object
    {
        $entry = DB::table('attendance_justifications')->where('group_id', $group->id)->find($proof);
        abort_unless($entry, 404);

        return $entry;
    }
}
