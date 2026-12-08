<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogRequest;
use App\Models\AcademicYear;
use App\Models\DirectorObservation;
use App\Models\Grade;
use App\Models\GradeSubject;
use App\Models\Group;
use App\Models\Period;
use App\Models\Score;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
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
                $record->fill($data)->save();
            });
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'constraint failed')) {
                throw $exception;
            }
            throw ValidationException::withMessages(['catalog' => 'Ya existe un registro con esos datos o hay relaciones incompatibles.']);
        }

        return redirect()->route('catalog.index', $section)->with('status', 'Cambios guardados.');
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
        if ($section === 'groups') {
            $level = Grade::findOrFail($data['grade_id'])->numeric_level;
            if (intdiv((int) $data['code'], 100) !== $level || (int) $data['code'] % 100 === 0) {
                throw ValidationException::withMessages(['code' => 'Usa el nivel del grado seguido de dos dígitos de sección, por ejemplo 502.']);
            }
        }
        if (in_array($section, ['enrollments', 'assignments'], true)) {
            $group = Group::findOrFail($data['group_id']);
            $data['academic_year_id'] = $group->academic_year_id;
            if ($section === 'assignments' && ! GradeSubject::where('grade_id', $group->grade_id)->where('subject_id', $data['subject_id'])->exists()) {
                throw ValidationException::withMessages(['subject_id' => 'Incluye la materia en el plan de estudios del grado.']);
            }
        }
        if (! $record->exists) {
            return;
        }
        $keyFields = match ($section) {
            'groups' => ['academic_year_id', 'grade_id'],
            'periods' => ['academic_year_id', 'number'],
            'curriculum' => ['grade_id', 'subject_id'],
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
            'curriculum' => TeachingAssignment::where('subject_id', $record->getOriginal('subject_id'))->whereHas('group', fn ($q) => $q->where('grade_id', $record->getOriginal('grade_id')))->exists(),
            'enrollments' => $record->scores()->exists() || $record->directorObservations()->exists(),
            'assignments' => Score::where('subject_id', $record->getOriginal('subject_id'))->whereHas('enrollment', fn ($q) => $q->where('group_id', $record->getOriginal('group_id')))->exists(),
            default => false,
        };
        if ($inUse) {
            throw ValidationException::withMessages(['catalog' => 'Este cambio afecta relaciones o resultados académicos existentes.']);
        }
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
                if ($section === 'teachers') {
                    if ($record->teacher?->directedGroups()->exists()) {
                        throw ValidationException::withMessages(['catalog' => 'Reasigna la dirección de los grupos antes de eliminar al profesor.']);
                    }
                    $record->teacher?->delete();
                }
                if ($section === 'curriculum' && TeachingAssignment::where('subject_id', $record->subject_id)->whereHas('group', fn ($q) => $q->where('grade_id', $record->grade_id))->exists()) {
                    throw ValidationException::withMessages(['catalog' => 'La materia tiene carga académica en este grado.']);
                }
                $record->delete();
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
