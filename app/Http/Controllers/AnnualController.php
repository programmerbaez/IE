<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Student;
use App\Services\AcademicClosing;
use App\Services\AnnualResults;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AnnualController extends Controller
{
    public function __construct(private readonly AnnualResults $results, private readonly AcademicClosing $closing) {}

    public function index(): View|RedirectResponse
    {
        $year = AcademicYear::orderByDesc('is_current')->orderByDesc('year')->first();

        return $year ? redirect()->route('annual.show', [$year, 'results']) : view('ie.annual', ['year' => null]);
    }

    public function show(AcademicYear $year, string $section): View
    {
        $years = AcademicYear::orderByDesc('year')->get();
        $closure = $this->closing->latestClosure($year);
        if ($section === 'promotion') {
            $destination = $this->closing->nextYear($year);
            $promotion = $year->finalized_at !== null ? $this->closing->promotionPreview($year, $destination) : null;

            return view('ie.annual', compact('year', 'years', 'section', 'closure', 'destination', 'promotion'));
        }

        $preview = $this->results->preview($year);
        if ($year->finalized_at !== null && $closure !== null) {
            $preview['items'] = DB::table('annual_results')->where('year_closure_id', $closure->id)->orderBy('id')->get()
                ->mapWithKeys(function (object $row): array {
                    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $snapshot['decision'] = $row->outcome;

                    return [$row->enrollment_id => $snapshot];
                })->all();
        }

        $recoveries = $section === 'recoveries'
            ? DB::table('academic_recoveries')->join('year_subjects', 'year_subjects.id', '=', 'academic_recoveries.year_subject_id')
                ->where('year_subjects.academic_year_id', $year->id)->orderByDesc('academic_recoveries.id')
                ->get(['academic_recoveries.*', 'year_subjects.subject_name'])
            : collect();
        $policyVersion = $this->results->sign([$year->id, $preview['policy']]);

        return view('ie.annual', compact('year', 'years', 'section', 'closure', 'preview', 'recoveries', 'policyVersion'));
    }

    public function policy(Request $request, AcademicYear $year): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'minimum' => ['required', 'numeric', 'between:1,5', 'decimal:0,3'],
            'precision' => ['required', 'integer', 'between:0,3'],
            'allowed_failed' => ['required', 'integer', 'between:0,100'],
            'annual_minimum' => ['nullable', 'numeric', 'between:1,5', 'decimal:0,3'],
            'max_absences' => ['nullable', 'integer', 'between:0,100000'],
            'basic' => ['required', 'numeric', 'between:1,5', 'decimal:0,3'],
            'high' => ['required', 'numeric', 'between:1,5', 'decimal:0,3', 'gt:basic'],
            'superior' => ['required', 'numeric', 'between:1,5', 'decimal:0,3', 'gt:high'],
            'recovery_mode' => ['required', Rule::in(['highest', 'replace', 'capped'])],
            'recovery_minimum' => ['required', 'numeric', 'between:1,5', 'decimal:0,3'],
            'recovery_attempts' => ['required', 'integer', 'between:0,20'],
            'exceptions_enabled' => ['required', 'boolean'],
            'exception_notes' => ['nullable', 'string', 'max:2000'],
            'areas' => ['nullable', 'string', 'max:4000'],
        ]);
        $areas = [];
        foreach (preg_split('/\R/u', $data['areas'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (! preg_match('/^\s*([^=]+?)\s*=\s*([1-5](?:\.[0-9]{1,3})?)\s*$/uD', $line, $matches)
                || (float) $matches[2] > 5 || isset($areas[$matches[1]])) {
                throw ValidationException::withMessages(['areas' => 'Escribe un área distinta por línea en el formato Nombre = 3.0.']);
            }
            $areas[$matches[1]] = (float) $matches[2];
        }
        ksort($areas);
        $settings = [
            'minimum' => (float) $data['minimum'], 'precision' => (int) $data['precision'], 'allowed_failed' => (int) $data['allowed_failed'],
            'annual_minimum' => isset($data['annual_minimum']) ? (float) $data['annual_minimum'] : null,
            'max_absences' => isset($data['max_absences']) ? (int) $data['max_absences'] : null,
            'scale' => ['basic' => (float) $data['basic'], 'high' => (float) $data['high'], 'superior' => (float) $data['superior']],
            'recovery_mode' => $data['recovery_mode'], 'recovery_minimum' => (float) $data['recovery_minimum'],
            'recovery_attempts' => (int) $data['recovery_attempts'], 'areas' => $areas,
            'exceptions_enabled' => (bool) $data['exceptions_enabled'], 'exception_notes' => $data['exception_notes'] ?? null,
        ];
        $this->closing->policy($request->user(), $year, $settings, $data['version']);

        return redirect()->route('annual.show', [$year, 'policy'])->with('status', 'Criterios guardados.');
    }

    public function decide(Request $request, Enrollment $enrollment): RedirectResponse
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['promoted', 'not_promoted', 'graduated', 'special'])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'version' => ['required', 'string', 'size:64'],
        ]);
        $this->closing->decide($request->user(), $enrollment, $data['outcome'], $data['reason'] ?? null, $data['version']);

        return redirect()->route('annual.show', [$enrollment->academic_year_id, 'results'])->with('status', 'Decisión registrada.');
    }

    public function recover(Request $request, Enrollment $enrollment): RedirectResponse
    {
        $data = $request->validate([
            'subject_id' => ['required', 'integer', 'min:1'],
            'score' => ['required', 'numeric', 'decimal:0,2', 'between:1,5'],
            'performed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'observation' => ['required', 'string', 'max:2000'],
            'version' => ['required', 'string', 'size:64'],
        ]);
        $this->closing->recover($request->user(), $enrollment, $data);

        return redirect()->route('annual.show', [$enrollment->academic_year_id, 'recoveries'])->with('status', 'Recuperación registrada.');
    }

    public function close(Request $request, AcademicYear $year): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'string', 'size:64'], 'confirm' => ['accepted']]);
        $this->closing->close($request->user(), $year, $data['version']);

        return redirect()->route('annual.show', [$year, 'close'])->with('status', 'Año cerrado. Resultados consolidados.');
    }

    public function reopen(Request $request, AcademicYear $year): RedirectResponse
    {
        abort_unless($request->user()->can_reopen_academic_year, 403);
        $data = $request->validate(['version' => ['required', 'string', 'size:64'], 'reason' => ['required', 'string', 'max:1000']]);
        $this->closing->reopen($request->user(), $year, $data['reason'], $data['version']);

        return redirect()->route('annual.show', [$year, 'close'])->with('status', 'Año reabierto. La edición anterior sigue en el historial.');
    }

    public function promotionPreview(Request $request, AcademicYear $year, AcademicYear $destination): View
    {
        abort_unless($year->finalized_at !== null && $destination->allowsEditing() && $this->closing->nextYear($year)?->id === $destination->id, 403);
        $this->unpackSelections($request);
        $data = $request->validate(['groups' => ['required', 'array'], 'groups.*' => ['nullable', 'integer', 'min:1']]);
        $promotion = $this->closing->promotionPreview($year, $destination, $data['groups']);
        if ($promotion['selected'] === []) {
            throw ValidationException::withMessages(['groups' => 'Selecciona al menos un grupo de destino.']);
        }

        return view('ie.annual-promotion-preview', compact('year', 'destination', 'promotion'));
    }

    public function transfer(Request $request, AcademicYear $year, AcademicYear $destination): RedirectResponse
    {
        $this->unpackSelections($request);
        $data = $request->validate(['groups' => ['required', 'array'], 'groups.*' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'string', 'size:64'], 'confirm' => ['accepted']]);
        $count = $this->closing->transfer($request->user(), $year, $destination, $data['groups'], $data['version']);

        return redirect()->route('annual.show', [$year, 'promotion'])->with('status', "{$count} matrículas creadas.");
    }

    private function unpackSelections(Request $request): void
    {
        if (! $request->has('selection_payload')) {
            return;
        }
        $payload = $request->validate(['selection_payload' => ['required', 'string', 'json']]);
        $request->merge(['groups' => json_decode($payload['selection_payload'], true, flags: JSON_THROW_ON_ERROR)]);
    }

    public function history(Student $student): View
    {
        $enrollments = $student->enrollments()->with(['academicYear.periods', 'group.grade'])->get()
            ->sortByDesc('academicYear.year');
        $editions = DB::table('annual_results')->whereIn('enrollment_id', $enrollments->modelKeys())
            ->join('year_closures', 'year_closures.id', '=', 'annual_results.year_closure_id')->orderByDesc('year_closures.id')
            ->get(['annual_results.*', 'year_closures.closed_at', 'year_closures.reopened_at'])->groupBy('enrollment_id');

        return view('ie.student-history', compact('student', 'enrollments', 'editions'));
    }
}
