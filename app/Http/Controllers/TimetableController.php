<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Teacher;
use App\Services\AuditOperation;
use App\Services\Timetable;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TimetableController extends Controller
{
    public function __construct(private readonly Timetable $schedule) {}

    public function index(Request $request)
    {
        $years = AcademicYear::orderByDesc('year')->get();
        $year = $request->filled('year') ? $years->findOrFail($request->integer('year')) : ($years->firstWhere('is_current', 1) ?? $years->first());
        $admin = $request->user()->role === 'admin';
        $versions = DB::table('timetable_versions')->where('academic_year_id', $year?->id)
            ->when(! $admin, fn ($q) => $q->whereNotNull('published_at'))->orderByDesc('id')->get();

        return view('ie.timetable-index', compact('years', 'year', 'versions', 'admin'));
    }

    public function configuration(AcademicYear $year)
    {
        $shifts = DB::table('school_shifts')->where('academic_year_id', $year->id)->get();
        $blocks = DB::table('school_blocks')->whereIn('school_shift_id', $shifts->pluck('id'))->orderBy('starts')->get()->groupBy('school_shift_id');
        $groups = $year->groups()->orderBy('code')->get();
        $teachers = Teacher::with('user')->get();
        $rooms = DB::table('school_rooms')->where('academic_year_id', $year->id)->orderBy('name')->get();
        $windows = DB::table('school_availability')->where('academic_year_id', $year->id)->orderBy('teacher_id')->orderBy('weekday')->get();

        return view('ie.timetable-settings', compact('year', 'shifts', 'blocks', 'groups', 'teachers', 'rooms', 'windows'));
    }

    public function configure(Request $request, AcademicYear $year, string $kind)
    {
        $data = $request->validate(match ($kind) {
            'shift' => ['name' => 'required|string|max:80', 'days' => 'required|array|min:1|max:7', 'days.*' => 'integer|between:1,7|distinct', 'starts' => 'required|date_format:H:i', 'ends' => 'required|date_format:H:i|after:starts'],
            'block' => ['name' => 'required|string|max:80', 'school_shift_id' => 'required|integer', 'starts' => 'required|date_format:H:i', 'ends' => 'required|date_format:H:i|after:starts', 'is_break' => 'required|boolean'],
            'room' => ['name' => 'required|string|max:80', 'group_id' => 'nullable|integer'],
            'availability' => ['teacher_id' => 'required|exists:teachers,id', 'weekday' => 'required|integer|between:1,7', 'starts' => 'required|date_format:H:i', 'ends' => 'required|date_format:H:i|after:starts', 'available' => 'required|boolean'],
            default => abort(404),
        });
        $tables = ['shift' => 'school_shifts', 'block' => 'school_blocks', 'room' => 'school_rooms', 'availability' => 'school_availability'];
        AuditOperation::run($request->user(), null, 1, function () use ($year, $kind, $data, $tables): void {
            $this->editable($year);
            if (isset($data['starts'])) {
                $data['starts'] = Timetable::minutes($data['starts']);
                $data['ends'] = Timetable::minutes($data['ends']);
            }
            if ($kind === 'block') {
                $shift = DB::table('school_shifts')->where('academic_year_id', $year->id)->find($data['school_shift_id']);
                if (! $shift || $data['starts'] < $shift->starts || $data['ends'] > $shift->ends
                    || DB::table('school_blocks')->where('school_shift_id', $shift->id)->where('starts', '<', $data['ends'])->where('ends', '>', $data['starts'])->exists()) {
                    $this->schedule->invalid('El bloque se superpone con otro bloque o queda fuera de la jornada.');
                }
            } else {
                $data['academic_year_id'] = $year->id;
            }
            if ($kind === 'shift') {
                $data['days'] = json_encode(array_map('intval', $data['days']), JSON_THROW_ON_ERROR);
            }
            if ($kind === 'room' && isset($data['group_id']) && ! $year->groups()->whereKey($data['group_id'])->exists()) {
                $this->schedule->invalid('El grupo reservado debe pertenecer al año.');
            }
            $table = $tables[$kind];
            if (DB::table($table)->where($data)->exists()) {
                return;
            }
            if (in_array($kind, ['shift', 'room'], true) && DB::table($table)->where('academic_year_id', $year->id)->where('name', $data['name'])->exists()) {
                $this->schedule->invalid('El nombre ya está en uso en este año.');
            }
            $id = DB::table($table)->insertGetId($data);
            AuditOperation::record($table, $id, 'create', null, $data, $year);
        });

        return back()->with('status', 'Configuración guardada.');
    }

    public function removeAvailability(Request $request, AcademicYear $year, int $window)
    {
        AuditOperation::run($request->user(), null, 1, function () use ($year, $window): void {
            $this->editable($year);
            $query = DB::table('school_availability')->where('academic_year_id', $year->id)->where('id', $window);
            $old = $query->first() ?? abort(404);
            $query->delete();
            AuditOperation::record('school_availability', $window, 'delete', (array) $old, null, $year);
        });

        return back()->with('status', 'Ventana eliminada.');
    }

    public function create(Request $request, AcademicYear $year)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on', 'hour_minutes' => 'required|integer|between:15,90', 'copy' => 'nullable|integer']);
        $id = AuditOperation::run($request->user(), null, 1, function () use ($year, $data): int {
            $this->editable($year);
            $version = collect($data)->except('copy')->all() + ['academic_year_id' => $year->id];
            $id = DB::table('timetable_versions')->insertGetId($version);
            if (isset($data['copy'])) {
                $source = $this->schedule->version($year, $data['copy']);
                $draft = $this->schedule->version($year, $id);
                $plan = $this->schedule->planning($year, $draft);
                $rows = [];
                foreach (DB::table('timetable_entries')->where('timetable_version_id', $source->id)->get() as $entry) {
                    $candidate = $this->schedule->candidate($draft, (array) $entry, $plan);
                    $limit = $plan['assignments'][$candidate['assignment_id']]->weekly_hours * $draft->hour_minutes;
                    if ($error = $this->schedule->conflict($candidate, $rows, $plan['windows'], $limit)) {
                        $this->schedule->invalid('La copia no es compatible. '.$error);
                    }
                    $rows[] = (object) $candidate;
                }
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::table('timetable_entries')->insert(array_map(fn ($row) => (array) $row, $chunk));
                }
            }
            AuditOperation::record('timetable_versions', $id, 'create', null, $version + ['source_version' => $data['copy'] ?? null], $year);

            return $id;
        });

        return redirect()->route('timetable.show', [$year, $id]);
    }

    private function viewData(Request $request, AcademicYear $year, int $version): array
    {
        $version = $this->schedule->version($year, $version);
        $user = $request->user();
        $admin = $user->role === 'admin';
        abort_unless($admin || $version->published_at, 403);
        $filters = $request->validate(['group' => 'nullable|integer', 'shift' => 'nullable|integer', 'teacher' => 'nullable|integer', 'room' => 'nullable|integer']);
        $plan = $this->schedule->planning($year, $version);
        $groups = $year->groups()->orderBy('code')->get();
        $shifts = DB::table('school_shifts')->where('academic_year_id', $year->id)->get()->keyBy('id');
        $teacherId = $user->teacher?->id ?? 0;
        if (! $admin) {
            $authorized = $plan['assignments']->where('teacher_id', $teacherId)->pluck('group_id')->unique()->all();
            $groups = $groups->filter(fn ($group) => $group->director_teacher_id === $teacherId || in_array($group->id, $authorized, true));
            if (! empty($filters['group'])) {
                abort_unless($groups->contains('id', (int) $filters['group']), 403);
            }
            $plan['entries'] = $plan['entries']->filter(fn ($entry) => $entry->teacher_id === $teacherId || (! empty($filters['group']) && $entry->group_id === (int) $filters['group']));
            unset($filters['teacher'], $filters['room']);
        }
        $labels = DB::table('teachers')->join('users', 'users.id', '=', 'teachers.user_id')->pluck('users.name', 'teachers.id');
        $visible = $plan['entries']->filter(fn ($row) => (empty($filters['group']) || $row->group_id === (int) $filters['group'])
            && (empty($filters['teacher']) || $row->teacher_id === (int) $filters['teacher'])
            && (empty($filters['room']) || $row->school_room_id === (int) $filters['room'])
            && (empty($filters['shift']) || $plan['blocks']->get($row->school_block_id)?->school_shift_id === (int) $filters['shift']));
        $coverage = $admin ? $this->schedule->coverage($version, $plan) : collect();
        $exceptions = DB::table('timetable_exceptions as special')->join('timetable_entries as timed', 'timed.id', '=', 'special.timetable_entry_id')
            ->join('subjects', 'subjects.id', '=', 'timed.subject_id')->where('timed.timetable_version_id', $version->id)
            ->where(fn ($q) => $q->whereIn('timed.id', $visible->keys())
                ->when(! $admin && empty($filters['group']), fn ($q) => $q->orWhere('special.teacher_id', $teacherId)))
            ->orderBy('special.day')->get(['special.*', 'timed.starts', 'timed.group_id', 'subjects.name as subject']);
        $unassigned = $admin ? $this->schedule->unassigned($year) : collect();
        $editable = $admin && $version->state === 'draft' && $year->allowsEditing();
        $conflicts = $editable ? $this->schedule->draftConflicts($version, $plan) : collect();

        return compact('year', 'version', 'admin', 'plan', 'visible', 'filters', 'groups', 'shifts', 'labels', 'coverage', 'exceptions', 'unassigned', 'editable', 'conflicts');
    }

    public function show(Request $request, AcademicYear $year, int $version)
    {
        return view('ie.timetable', $this->viewData($request, $year, $version));
    }

    public function pdf(Request $request, AcademicYear $year, int $version)
    {
        return Pdf::loadView('ie.timetable-pdf', $this->viewData($request, $year, $version))->setPaper('letter', 'landscape')->download('horario-'.$year->year.'.pdf');
    }

    public function entry(Request $request, AcademicYear $year, int $version)
    {
        $data = $request->validate(['entry_id' => 'nullable|integer', 'assignment_id' => 'required|integer', 'school_block_id' => 'required|integer',
            'school_room_id' => 'nullable|integer', 'weekday' => 'required|integer|between:1,7']);
        AuditOperation::run($request->user(), null, 1, function () use ($year, $version, $data): void {
            $draft = $this->draft($year, $version);
            $plan = $this->schedule->planning($year, $draft);
            $old = isset($data['entry_id']) ? ($plan['entries']->get($data['entry_id']) ?? abort(404)) : null;
            $row = $this->schedule->candidate($draft, $data, $plan);
            $limit = $plan['assignments'][$row['assignment_id']]->weekly_hours * $draft->hour_minutes;
            if ($error = $this->schedule->conflict($row, $plan['entries']->except([$old?->id]), $plan['windows'], $limit)) {
                $this->schedule->invalid($error);
            }
            if ($old) {
                DB::table('timetable_entries')->where('id', $old->id)->update($row);
                $id = $old->id;
            } else {
                $id = DB::table('timetable_entries')->insertGetId($row);
            }
            AuditOperation::record('timetable_entries', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $row, $year);
        });

        return back()->with('status', 'Clase guardada.');
    }

    public function remove(Request $request, AcademicYear $year, int $version, int $entry)
    {
        AuditOperation::run($request->user(), null, 1, function () use ($year, $version, $entry): void {
            $this->draft($year, $version);
            $query = DB::table('timetable_entries')->where('timetable_version_id', $version)->where('id', $entry);
            $old = $query->first() ?? abort(404);
            $query->delete();
            AuditOperation::record('timetable_entries', $entry, 'delete', (array) $old, null, $year);
        });

        return back()->with('status', 'Clase retirada del borrador.');
    }

    public function publish(Request $request, AcademicYear $year, int $version)
    {
        $request->validate(['confirm' => 'accepted']);
        AuditOperation::run($request->user(), null, 1, function () use ($year, $version): void {
            $draft = $this->draft($year, $version);
            $today = today()->toDateString();
            $plan = $this->schedule->planning($year, $draft);
            if ($draft->starts_on < $today || $plan['entries']->isEmpty() || $this->schedule->unassigned($year)->isNotEmpty() || $this->schedule->coverage($draft, $plan)->contains(fn ($item) => $item['target'] !== $item['scheduled'])) {
                $this->schedule->invalid('La vigencia debe empezar hoy o después y toda la carga debe coincidir con el plan.');
            }
            if ($this->schedule->draftConflicts($draft, $plan)->isNotEmpty()) {
                $this->schedule->invalid('Hay conflictos pendientes. Revisa las clases marcadas en el borrador.');
            }
            $overlap = DB::table('timetable_versions')->whereNotNull('published_at')->where('starts_on', '<=', $draft->ends_on)
                ->whereRaw('min(ends_on, coalesce(ends_override, ends_on)) >= ?', [$draft->starts_on])->get();
            foreach ($overlap as $previous) {
                if ($previous->academic_year_id !== $year->id || $previous->starts_on >= $draft->starts_on
                    || DB::table('attendance_sessions')->where('day', '>=', $draft->starts_on)->whereNotNull('subject_id')
                        ->whereIn('period_id', $year->periods()->select('id'))->exists()
                    || DB::table('timetable_exceptions')->where('day', '>=', $draft->starts_on)->whereIn('timetable_entry_id',
                        DB::table('timetable_entries')->where('timetable_version_id', $previous->id)->select('id'))->exists()) {
                    $this->schedule->invalid('La vigencia coincide con otro horario o con asistencia ya registrada.');
                }
                $change = ['state' => 'archived', 'ends_override' => Carbon::parse($draft->starts_on)->subDay()->toDateString()];
                DB::table('timetable_versions')->where('id', $previous->id)->update($change);
                AuditOperation::record('timetable_versions', $previous->id, 'update', (array) $previous, $change, $year);
            }
            DB::table('timetable_versions')->where('id', $version)->update(['state' => 'published', 'published_at' => now()]);
            AuditOperation::record('timetable_versions', $version, 'publish', ['state' => 'draft'], ['state' => 'published'], $year);
        });

        return back()->with('status', 'Horario publicado.');
    }

    public function archive(Request $request, AcademicYear $year, int $version)
    {
        AuditOperation::run($request->user(), null, 1, function () use ($year, $version): void {
            $record = $this->schedule->version($year, $version);
            abort_unless($record->state === 'draft' || ($record->state === 'published' && $record->ends_on < today()->toDateString()), 403);
            DB::table('timetable_versions')->where('id', $version)->update(['state' => 'archived']);
            AuditOperation::record('timetable_versions', $version, 'update', ['state' => $record->state], ['state' => 'archived'], $year);
        });

        return back()->with('status', 'Versión archivada.');
    }

    public function exception(Request $request, AcademicYear $year, int $version, int $entry)
    {
        $data = $request->validate(['day' => 'required|date_format:Y-m-d|after_or_equal:today', 'teacher_id' => 'nullable|exists:teachers,id',
            'operation' => ['required', Rule::in(['cancel', 'substitute', 'restore'])], 'reason' => 'required|string|max:500']);
        AuditOperation::run($request->user(), $data['reason'], 1, function () use ($year, $version, $entry, $data): void {
            $this->editable($year);
            $this->schedule->version($year, $version);
            $date = Carbon::parse($data['day']);
            $occurrences = $this->schedule->onDate($year->id, $data['day'], $date->isoWeekday())->get()->keyBy('id');
            $current = $occurrences->get($entry) ?? abort(404);
            abort_unless($current->timetable_version_id === $version, 404);
            if (DB::table('attendance_sessions')->where('day', $data['day'])->where(function ($q) use ($entry, $current): void {
                $q->where('timetable_entry_id', $entry)->orWhere(fn ($q) => $q->where('group_id', $current->group_id)->where('subject_id', $current->subject_id)->whereNull('timetable_entry_id'));
            })->exists()) {
                $this->schedule->invalid('La clase ya tiene asistencia para esa fecha.');
            }
            $query = DB::table('timetable_exceptions')->where('timetable_entry_id', $entry)->where('day', $data['day']);
            $old = $query->first();
            if ($data['operation'] !== 'cancel') {
                $teacher = $data['operation'] === 'restore' ? $current->teacher_id : (int) ($data['teacher_id'] ?? 0);
                abort_unless(Teacher::whereKey($teacher)->whereHas('user', fn ($q) => $q->where('is_active', true))->exists(), 422);
                $row = (array) $current;
                $row['teacher_id'] = $teacher;
                $others = $occurrences->except([$entry])->reject(fn ($other) => $other->cancelled)->map(function ($other) {
                    $other->teacher_id = $other->effective_teacher_id;

                    return $other;
                });
                $plan = $this->schedule->planning($year, $this->schedule->version($year, $version));
                if ($error = $this->schedule->conflict($row, $others, $plan['windows'])) {
                    $this->schedule->invalid($error);
                }
            }
            $change = ['cancelled' => $data['operation'] === 'cancel', 'teacher_id' => $data['operation'] === 'substitute' ? $teacher : null, 'reason' => $data['reason']];
            if ($data['operation'] === 'restore') {
                $query->delete();
            } else {
                DB::table('timetable_exceptions')->updateOrInsert(['timetable_entry_id' => $entry, 'day' => $data['day']], $change);
            }
            AuditOperation::record('timetable_exceptions', $entry, 'update', $old ? (array) $old : null, $change + ['day' => $data['day']], $year);
        });

        return back()->with('status', 'Excepción registrada.');
    }

    public function generate(Request $request, AcademicYear $year, int $version)
    {
        $data = $request->validate(['shift' => 'required|integer', 'group' => 'nullable|integer']);
        $count = AuditOperation::run($request->user(), null, 1, function () use ($year, $version, $data): int {
            $draft = $this->draft($year, $version);
            $plan = $this->schedule->planning($year, $draft);
            $blocks = $plan['blocks']->where('school_shift_id', $data['shift'])->where('is_break', false)->sortBy('starts');
            abort_if($blocks->isEmpty(), 422, 'Configura bloques de clase para esa jornada.');
            $placed = $plan['entries']->values()->all();
            $new = [];
            $stop = hrtime(true) + 600_000_000;
            $checks = 0;
            foreach ($this->schedule->coverage($draft, $plan)->sortByDesc(fn ($item) => $item['target'] - $item['scheduled']) as $item) {
                $a = $item['assignment'];
                if (! $a->weekly_hours || ! $a->is_active || (! empty($data['group']) && $a->group_id !== (int) $data['group'])) {
                    continue;
                }
                $remaining = $item['target'] - $item['scheduled'];
                while ($remaining > 0) {
                    $best = null;
                    $bestCost = PHP_INT_MAX;
                    foreach ($blocks as $block) {
                        if ($block->ends - $block->starts > $remaining) {
                            continue;
                        }
                        foreach (json_decode($block->days, true) as $day) {
                            if (++$checks > 12000 || hrtime(true) >= $stop || count($new) >= 500) {
                                break 4;
                            }
                            $row = $this->schedule->candidate($draft, ['assignment_id' => $a->id, 'school_block_id' => $block->id, 'weekday' => $day], $plan);
                            if ($this->schedule->conflict($row, $placed, $plan['windows'], $item['target'])) {
                                continue;
                            }
                            $cost = 30;
                            foreach ($placed as $other) {
                                if ($other->weekday === $day && $other->group_id === $a->group_id) {
                                    $cost += ($other->assignment_id === $a->id ? 50 : 2)
                                        - (($other->ends === $row['starts'] || $row['ends'] === $other->starts) ? 12 : 0);
                                }
                            }
                            if ($cost < $bestCost) {
                                $best = $row;
                                $bestCost = $cost;
                            }
                        }
                    }
                    if ($best === null) {
                        break;
                    }
                    foreach ($plan['rooms']->take(12) as $room) {
                        if ($room->group_id !== null && $room->group_id !== $a->group_id) {
                            continue;
                        }
                        $candidate = array_replace($best, ['school_room_id' => $room->id]);
                        if ($this->schedule->conflict($candidate, $placed, $plan['windows']) === null) {
                            $best = $candidate;
                            break;
                        }
                    }
                    $new[] = $best;
                    $placed[] = (object) $best;
                    $remaining -= $best['ends'] - $best['starts'];
                }
            }
            foreach (array_chunk($new, 100) as $chunk) {
                DB::table('timetable_entries')->insert($chunk);
            }
            if ($new) {
                AuditOperation::record('timetable_versions', $version, 'update', null, ['generated_classes' => count($new)], $year);
            }

            return count($new);
        });

        return back()->with('status', "Propuesta en borrador. Se agregaron {$count} clases. Revisa la carga pendiente.");
    }

    private function editable(AcademicYear $year): void
    {
        abort_unless($year->fresh()?->allowsEditing(), 403);
    }

    private function draft(AcademicYear $year, int $id): object
    {
        $this->editable($year);
        $record = $this->schedule->version($year, $id);
        abort_unless($record->state === 'draft', 403);

        return $record;
    }
}
