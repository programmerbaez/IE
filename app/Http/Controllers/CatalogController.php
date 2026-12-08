<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogRequest;
use App\Models\AcademicYear;
use App\Models\DirectorObservation;
use App\Models\Grade;
use App\Models\Group;
use App\Models\Period;
use App\Models\Score;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\YearSubject;
use App\Services\AcademicCatalog;
use App\Services\AuditOperation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CatalogController extends Controller
{
    private function definition(string $section): array
    {
        abort_unless(isset(AcademicCatalog::SECTIONS[$section]), 404);

        return AcademicCatalog::SECTIONS[$section];
    }

    private function records(string $section, string $model)
    {
        return $section === 'teachers' ? $model::where('role', 'teacher')->with('teacher') : $model::query();
    }

    public function index(string $section, ?int $id = null)
    {
        [$title, $model, $fields] = $this->definition($section);
        $query = $this->records($section, $model);
        $record = $id ? (clone $query)->findOrFail($id) : null;
        $options = [];
        foreach ($fields as $name => $field) {
            $type = $field[2] ?? null;
            if (isset($field[3])) {
                $items = match ($type) {
                    Group::class => $type::with('academicYear'),
                    Teacher::class => $type::with('user'),
                    default => $type::query(),
                };
                $options[$name] = $items->get()->sortBy($field[3], SORT_NATURAL | SORT_FLAG_CASE)->pluck($field[3], 'id');
            } elseif ($type === 'boolean') {
                $options[$name] = [1 => 'Sí', 0 => 'No'];
            } elseif (is_array($type)) {
                $options[$name] = array_is_list($type) ? array_combine($type, $type) : $type;
            }
        }
        $records = $query->orderByDesc('id')->paginate(18);

        $periodWeights = $section === 'periods'
            ? AcademicYear::has('periods', '=', 4)->with(['periods' => fn ($query) => $query->orderBy('number')])->orderByDesc('year')->get()
            : collect();

        $version = $record ? $this->recordVersion($record) : null;

        return view('ie.catalog', compact('title', 'section', 'fields', 'record', 'records', 'options', 'periodWeights', 'version'));
    }

    public function save(CatalogRequest $request, string $section, ?int $id = null)
    {
        [, $model] = $this->definition($section);
        try {
            $reason = $request->validated('reason');
            AuditOperation::run($request->user(), $reason, 1, function () use ($request, $section, $model, $id, $reason) {
                $record = $id ? $this->records($section, $model)->findOrFail($id) : new $model;
                if ($id) {
                    $this->checkVersion($this->recordVersion($record), $request->validated('version'));
                }
                $data = Arr::except($request->validated(), ['reason', 'version']);
                $this->protectYears($section, $record, $data);
                if ($section === 'periods' && $record->consolidated_at !== null && ! $record->is_active && $data['is_active'] && $reason === null) {
                    throw ValidationException::withMessages(['reason' => 'Escribe el motivo para reabrir el período.']);
                }
                $this->applyRules($section, $record, $data);

                if ($section === 'teachers') {
                    $profile = Arr::only($data, ['specialty', 'title']);
                    $data = Arr::except($data, array_keys($profile));
                    if (! isset($data['password'])) {
                        unset($data['password']);
                    }
                    $record->forceFill($data + ['role' => 'teacher'])->save();
                    $record->teacher()->updateOrCreate([], $profile);

                    return;
                }
                $before = $record->exists ? $record->getRawOriginal() : null;
                $record->fill($data)->save();
                if ($section === 'curriculum' && ($before === null || $record->wasChanged())) {
                    AuditOperation::record('year_subjects', $record->id, $before === null ? 'create' : 'update', $before, $record->getAttributes(), AcademicYear::findOrFail($record->academic_year_id));
                }
            });
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'attendance membership conflict')) {
                throw ValidationException::withMessages(['group_id' => 'El traslado o retiro coincide con asistencia o justificaciones ya registradas. Aplica el cambio cuando haya terminado ese intervalo.']);
            }
            if (! str_contains($exception->getMessage(), 'constraint failed')) {
                throw $exception;
            }
            throw ValidationException::withMessages(['catalog' => 'Ya existe un registro con esos datos o hay relaciones incompatibles.']);
        }

        return redirect()->route('catalog.index', $section)->with('status', 'Cambios guardados.');
    }

    private function protectYears(string $section, Model $record, array $data = []): void
    {
        if ($section === 'years') {
            abort_if($record->finalized_at !== null, 403, 'El año está cerrado.');

            return;
        }
        if (! in_array($section, ['periods', 'groups', 'curriculum', 'enrollments', 'assignments'], true)) {
            return;
        }

        $destination = isset($data['group_id'])
            ? Group::findOrFail($data['group_id'])->academic_year_id
            : ($data['academic_year_id'] ?? null);
        $years = array_filter([$record->academic_year_id, $destination]);
        abort_if(AcademicYear::whereIn('id', $years)->where(fn ($query) => $query->whereNotNull('finalized_at')->orWhere('editing_enabled', false))->exists(),
            403, 'El año está cerrado o la edición no está habilitada.');
    }

    private function applyRules(string $section, $record, array &$data): void
    {
        if ($section === 'years' && $data['is_current']) {
            AcademicYear::where('is_current', true)->where('id', '!=', $record->id ?? 0)->update(['is_current' => false]);
        }
        if ($section === 'grades' && $record->exists && (int) $data['numeric_level'] !== $record->numeric_level && Group::where('grade_id', $record->id)->exists()) {
            throw ValidationException::withMessages(['numeric_level' => 'El grado ya tiene grupos asociados.']);
        }
        if ($section === 'periods') {
            $others = Period::where('academic_year_id', $data['academic_year_id'])->where('id', '!=', $record->id ?? 0);
            $weight = $others->sum('weight') + $data['weight'];
            if ($weight > 100 || ($others->count() === 3 && $weight !== 100)) {
                throw ValidationException::withMessages(['weight' => 'El peso total de los cuatro períodos debe sumar 100 %.']);
            }
            if ($data['is_active']) {
                $others->where('is_active', true)->update(['is_active' => false]);
            }
        }
        if ($section === 'curriculum') {
            $grade = Grade::findOrFail($data['grade_id']);
            $subject = Subject::findOrFail($data['subject_id']);
            $sameGrade = $record->grade_id === $grade->id;
            $sameSubject = $record->subject_id === $subject->id;
            $data['grade_name'] = $sameGrade ? $record->grade_name : $grade->name;
            $data['grade_level'] = $sameGrade ? $record->grade_level : $grade->numeric_level;
            $data['subject_name'] ??= $sameSubject ? $record->subject_name : $subject->name;
            $data['area_name'] ??= $sameSubject ? $record->area_name : $subject->area_name;
        }
        if ($section === 'groups') {
            $level = Grade::findOrFail($data['grade_id'])->numeric_level;
            if (intdiv((int) $data['code'], 100) !== $level || (int) $data['code'] % 100 === 0) {
                throw ValidationException::withMessages(['code' => 'Usa el nivel del grado seguido de dos dígitos de sección, por ejemplo 502.']);
            }
        }
        if (in_array($section, ['enrollments', 'assignments'], true)) {
            $group = Group::findOrFail($data['group_id']);
            $data['academic_year_id'] = $group->academic_year_id;
            if ($section === 'assignments' && ! YearSubject::forGroup($group)->where('subject_id', $data['subject_id'])->exists()) {
                throw ValidationException::withMessages(['subject_id' => 'Incluye la materia en el plan de estudios del grado.']);
            }
        }
        if (! $record->exists) {
            return;
        }
        $keyFields = match ($section) {
            'groups' => ['academic_year_id', 'grade_id'],
            'periods' => ['academic_year_id', 'number'],
            'curriculum' => ['academic_year_id', 'grade_id', 'subject_id'],
            'enrollments' => ['student_id', 'group_id', 'academic_year_id'],
            'assignments' => ['subject_id', 'group_id', 'academic_year_id'],
            default => [],
        };
        if (! $record->fill(Arr::only($data, $keyFields))->isDirty($keyFields)) {
            return;
        }
        $inUse = match ($section) {
            'groups' => $record->assignments()->exists() || $record->enrollments()->exists(),
            'periods' => Score::where('period_id', $record->id)->exists() || DirectorObservation::where('period_id', $record->id)->exists(),
            'curriculum' => $this->curriculumInUse($record),
            'enrollments' => $record->scores()->exists() || $record->directorObservations()->exists(),
            'assignments' => Score::where('subject_id', $record->getOriginal('subject_id'))->whereHas('enrollment', fn ($q) => $q->where('group_id', $record->getOriginal('group_id')))->exists(),
            default => false,
        };
        if ($inUse) {
            throw ValidationException::withMessages(['catalog' => 'Este cambio afecta relaciones o resultados académicos existentes.']);
        }
    }

    private function curriculumInUse(YearSubject $record): bool
    {
        $year = $record->getOriginal('academic_year_id');
        $grade = $record->getOriginal('grade_id');
        $subject = $record->getOriginal('subject_id');

        return TeachingAssignment::where('academic_year_id', $year)->where('subject_id', $subject)
            ->whereHas('group', fn ($query) => $query->where('grade_id', $grade))->exists()
            || Score::where('subject_id', $subject)->whereHas('enrollment', fn ($query) => $query->where('academic_year_id', $year)
                ->whereHas('group', fn ($group) => $group->where('grade_id', $grade)))->exists();
    }

    public function saveWeights(Request $request, AcademicYear $year)
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'weights' => ['required', 'array:1,2,3,4', 'size:4'],
            'weights.*' => ['required', 'integer', 'between:1,100'],
        ]);
        $weights = $data['weights'];

        if (array_sum($weights) !== 100) {
            throw ValidationException::withMessages(['weights' => 'Los cuatro pesos deben sumar 100 %.']);
        }

        AuditOperation::run($request->user(), null, count($weights), function () use ($year, $weights, $data) {
            abort_unless($year->fresh()?->allowsEditing(), 403);
            $periods = $year->periods()->orderBy('number')->get()->keyBy('number');
            abort_unless($periods->count() === 4, 404);
            $this->checkVersion(AuditOperation::version(...$periods->values()), $data['version']);
            foreach ($weights as $number => $weight) {
                $periods[$number]->update(['weight' => $weight]);
            }
        });

        return redirect()->route('catalog.index', 'periods')->with('status', 'Pesos actualizados.');
    }

    private function recordVersion(Model $record): string
    {
        return $record->relationLoaded('teacher') && $record->teacher
            ? AuditOperation::version($record, $record->teacher)
            : AuditOperation::version($record);
    }

    private function checkVersion(string $current, string $submitted): void
    {
        if (! hash_equals($current, $submitted)) {
            throw ValidationException::withMessages(['version' => 'Otra persona modificó estos datos. Recarga la página y revisa los cambios antes de continuar.']);
        }
    }

    public function destroy(Request $request, string $section, int $id)
    {
        [, $model] = $this->definition($section);
        $data = $request->validate(['version' => ['required', 'string', 'size:64']]);
        try {
            AuditOperation::run($request->user(), null, 1, function () use ($section, $model, $id, $data) {
                $record = $this->records($section, $model)->findOrFail($id);
                $this->checkVersion($this->recordVersion($record), $data['version']);
                $this->protectYears($section, $record);
                if ($section === 'teachers') {
                    if ($record->teacher?->directedGroups()->exists()) {
                        throw ValidationException::withMessages(['catalog' => 'Reasigna la dirección de los grupos antes de eliminar al profesor.']);
                    }
                    $record->teacher?->delete();
                }
                if ($section === 'curriculum' && $this->curriculumInUse($record)) {
                    throw ValidationException::withMessages(['catalog' => 'La materia tiene carga académica en este grado.']);
                }
                $record->delete();
                if ($section === 'curriculum') {
                    AuditOperation::record('year_subjects', $record->id, 'delete', $record->getRawOriginal(), null, AcademicYear::findOrFail($record->academic_year_id));
                }
            });
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'FOREIGN KEY constraint failed')) {
                throw $exception;
            }

            return back()->withErrors(['catalog' => 'El registro se usa en otros datos académicos.']);
        }

        return redirect()->route('catalog.index', $section)->with('status', 'Registro eliminado.');
    }
}
