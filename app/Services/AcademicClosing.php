<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcademicClosing
{
    public function __construct(private readonly AnnualResults $results) {}

    public function policy(User $actor, AcademicYear $year, array $policy, string $version): void
    {
        AuditOperation::run($actor, null, 1, function () use ($year, $policy, $version): void {
            abort_unless($year->fresh()?->allowsEditing(), 403);
            $previous = $year->assessmentPolicy();
            $this->check($this->results->sign([$year->id, $previous]), $version);
            if ($previous === $policy) {
                return;
            }
            DB::table('annual_policies')->updateOrInsert(['academic_year_id' => $year->id], ['settings' => $this->json($policy)]);
            AuditOperation::record('annual_policies', $year->id, $previous === null ? 'create' : 'update', $previous, $policy, $year);
        });
    }

    public function decide(User $actor, Enrollment $enrollment, string $outcome, ?string $reason, string $version): void
    {
        AuditOperation::run($actor, $reason, 1, function () use ($actor, $enrollment, $outcome, $reason, $version): void {
            $enrollment = $enrollment->fresh(['academicYear', 'group']);
            abort_unless($enrollment?->academicYear->allowsEditing(), 403);
            $year = $enrollment->academicYear;
            $preview = $this->results->preview($year);
            $item = $preview['items'][$enrollment->id];
            $prior = DB::table('promotion_decisions')->where('enrollment_id', $enrollment->id)->first();
            $this->check($this->decisionVersion($item), $version);
            $allowed = $item['grade_level'] === 11 ? ['graduated', 'not_promoted', 'special'] : ['promoted', 'not_promoted', 'special'];
            if (! in_array($outcome, $allowed, true) || in_array($item['recommendation'], ['pending', 'retired'], true)) {
                $this->invalid('outcome', 'La matrícula debe estar activa y tener resultados completos para decidir su promoción.');
            }
            if ($outcome === 'special' || $outcome !== $item['recommendation']) {
                if (! ($preview['policy']['exceptions_enabled'] ?? false)) {
                    $this->invalid('outcome', 'Los criterios de este año no habilitan decisiones excepcionales.');
                }
                if ($reason === null) {
                    $this->invalid('reason', 'Justifica la decisión excepcional o el cierre de una recuperación pendiente.');
                }
            }
            if ($prior?->basis === $item['basis'] && $prior->outcome === $outcome && $prior->reason === $reason) {
                return;
            }

            $decision = ['outcome' => $outcome, 'reason' => $reason, 'basis' => $item['basis'], 'decided_by' => $actor->id, 'decided_at' => now()];
            DB::table('promotion_decisions')->updateOrInsert(['enrollment_id' => $enrollment->id], $decision);
            AuditOperation::record('promotion_decisions', $enrollment->id, $prior ? 'update' : 'create',
                $prior ? ['outcome' => $prior->outcome, 'reason' => $prior->reason] : null,
                ['outcome' => $outcome, 'reason' => $reason], $year, $enrollment->group);
        });
    }

    public function decisionVersion(array $item): string
    {
        return $this->results->sign([$item['basis'], $item['decision'], $item['decision_reason']]);
    }

    public function recoveryVersion(array $subject, array $policy): string
    {
        return $this->results->sign([$subject['recovery_basis'], $subject['attempts'], $policy]);
    }

    public function recover(User $actor, Enrollment $enrollment, array $data): void
    {
        AuditOperation::run($actor, null, 1, function () use ($enrollment, $data): void {
            $enrollment = $enrollment->fresh(['academicYear', 'group']);
            abort_unless($enrollment?->academicYear->allowsEditing(), 403);
            $year = $enrollment->academicYear;
            $preview = $this->results->preview($year);
            $item = $preview['items'][$enrollment->id];
            $subject = $item['subjects'][$data['subject_id']] ?? null;
            if ($item['recommendation'] === 'retired' || ! ($subject['can_recover'] ?? false)) {
                $this->invalid('subject_id', 'La materia no tiene una recuperación disponible según los criterios configurados.');
            }
            $this->check($this->recoveryVersion($subject, $preview['policy']), $data['version']);
            $assignment = TeachingAssignment::where('group_id', $enrollment->group_id)->where('subject_id', $data['subject_id'])
                ->with('teacher.user')->first();
            if ($assignment === null) {
                $this->invalid('subject_id', 'Asigna primero el docente responsable de esta materia en el grupo.');
            }
            $policy = $preview['policy'];
            $score = (float) $data['score'];
            $record = [
                'enrollment_id' => $enrollment->id, 'year_subject_id' => $subject['id'],
                'teacher_id' => $assignment->teacher_id, 'teacher_name' => $assignment->teacher->user->name,
                'original_score' => $subject['raw'], 'recovery_score' => $score,
                'performed_on' => $data['performed_on'], 'observation' => $data['observation'],
                'passed' => round($score, $policy['precision'], PHP_ROUND_HALF_UP) >= $policy['minimum'],
                'basis' => $subject['recovery_basis'], 'created_at' => now(),
            ];
            $id = DB::table('academic_recoveries')->insertGetId($record);
            AuditOperation::record('academic_recoveries', $id, 'create', null, $record, $year, $enrollment->group);
        });
    }

    public function close(User $actor, AcademicYear $year, string $version): void
    {
        AuditOperation::run($actor, null, 1, function () use ($actor, $year, $version): void {
            $year = $year->fresh();
            if ($year->finalized_at !== null) {
                return;
            }
            abort_unless($year->allowsEditing(), 403);
            $preview = $this->results->preview($year);
            $this->check($preview['signature'], $version);
            if ($preview['issues'] !== [] || $preview['items'] === []) {
                $this->invalid('close', 'Resuelve las comprobaciones del año y verifica que existan matrículas.');
            }
            $rows = [];
            foreach ($preview['items'] as $id => $item) {
                $outcome = $item['recommendation'] === 'retired' ? 'retired' : $item['decision'];
                if ($outcome === null || ($outcome !== 'retired' && ($item['issues'] !== [] || $item['recommendation'] === 'pending'))) {
                    $this->invalid('close', 'Hay matrículas activas con notas incompletas o sin decisión vigente.');
                }
                $rows[] = ['enrollment_id' => $id, 'outcome' => $outcome, 'snapshot' => $this->json($item)];
            }

            $time = now();
            $closure = DB::table('year_closures')->insertGetId([
                'academic_year_id' => $year->id, 'closed_by' => $actor->id, 'closed_at' => $time,
                'settings' => $this->json($preview['policy']),
                'periods' => $this->json($preview['periods']->map->only(['id', 'number', 'name', 'weight'])->all()),
            ]);
            foreach (array_chunk($rows, 150) as $chunk) {
                DB::table('annual_results')->insert(array_map(fn (array $row): array => $row + ['year_closure_id' => $closure], $chunk));
            }
            $year->periods()->whereNull('consolidated_at')->update(['consolidated_at' => $time]);
            $year->update(['finalized_at' => $time, 'editing_enabled' => false]);
            AuditOperation::record('year_closures', $closure, 'close', null,
                ['students' => count($rows), 'finalized_at' => $time->toDateTimeString()], $year);
        });
    }

    public function reopen(User $actor, AcademicYear $year, string $reason, string $version): void
    {
        AuditOperation::run($actor, $reason, 1, function () use ($actor, $year, $reason, $version): void {
            abort_unless($actor->fresh()?->can_reopen_academic_year, 403);
            $year = $year->fresh();
            $this->check(AuditOperation::version($year), $version);
            abort_unless($year->finalized_at !== null, 409);
            $closure = $this->latestClosure($year);
            abort_unless($closure !== null && $closure->reopened_at === null, 409);
            $time = now();
            DB::table('year_closures')->where('id', $closure->id)->update([
                'reopened_at' => $time, 'reopened_by' => $actor->id, 'reopen_reason' => $reason,
            ]);
            $year->update(['finalized_at' => null, 'editing_enabled' => true]);
            AuditOperation::record('year_closures', $closure->id, 'reopen',
                ['finalized_at' => $closure->closed_at], ['reopened_at' => $time->toDateTimeString()], $year);
        });
    }

    public function latestClosure(AcademicYear $year): ?object
    {
        return DB::table('year_closures')->where('academic_year_id', $year->id)->latest('id')->first();
    }

    public function nextYear(AcademicYear $year): ?AcademicYear
    {
        return AcademicYear::where('year', '>', $year->year)->orderBy('year')->first();
    }

    public function promotionPreview(AcademicYear $year, ?AcademicYear $destination, array $selections = []): array
    {
        $closure = $this->latestClosure($year);
        $results = $closure ? DB::table('annual_results')
            ->join('enrollments', 'enrollments.id', '=', 'annual_results.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->where('year_closure_id', $closure->id)->where('students.status', 'active')
            ->whereIn('outcome', ['promoted', 'not_promoted'])->orderBy('annual_results.id')->get(['annual_results.*'])->keyBy('id') : collect();
        $groups = $destination?->groups()->with('grade')->orderBy('code')->get()->keyBy('id') ?? collect();
        $items = $results->map(function (object $result) use ($groups): array {
            $snapshot = json_decode($result->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $level = $snapshot['grade_level'] + ($result->outcome === 'promoted' ? 1 : 0);

            return [
                'id' => $result->id, 'enrollment_id' => $result->enrollment_id, 'student_id' => $snapshot['student_id'],
                'student_name' => $snapshot['student_name'], 'level' => $level, 'outcome' => $result->outcome,
                'groups' => $groups->filter(fn (Group $group): bool => $group->grade->numeric_level === $level),
            ];
        });
        $selected = [];
        $existing = $destination ? Enrollment::whereBelongsTo($destination)->whereIn('student_id', $items->pluck('student_id'))->get()->keyBy('student_id') : collect();
        foreach ($selections as $id => $groupId) {
            if ($groupId === null || $groupId === '') {
                continue;
            }
            $item = $items->get($id);
            if ($item === null || ! $item['groups']->has((int) $groupId)) {
                $this->invalid('groups', 'Un grupo seleccionado no corresponde al año y al grado de destino.');
            }
            $previous = $existing->get($item['student_id']);
            $selected[$id] = $item + [
                'group_id' => (int) $groupId, 'existing' => $previous,
                'conflict' => $previous !== null && ($previous->group_id !== (int) $groupId || $previous->status !== 'active'),
            ];
        }
        ksort($selected);
        $signature = $this->results->sign([$closure?->id, $destination?->id, array_map(fn (array $item): int => $item['group_id'], $selected)]);

        return compact('items', 'selected', 'existing', 'signature');
    }

    public function transfer(User $actor, AcademicYear $year, AcademicYear $destination, array $selections, string $version): int
    {
        return AuditOperation::run($actor, null, count(array_filter($selections)), function () use ($year, $destination, $selections, $version): int {
            $year = $year->fresh();
            $destination = $destination->fresh();
            abort_unless($year->finalized_at !== null && $destination?->allowsEditing() && $this->nextYear($year)?->id === $destination->id, 403);
            $preview = $this->promotionPreview($year, $destination, $selections);
            $this->check($preview['signature'], $version);
            if ($preview['selected'] === [] || collect($preview['selected'])->contains('conflict', true)) {
                $this->invalid('groups', 'Selecciona destinos válidos y resuelve las matrículas que ya existen en otro grupo o están retiradas.');
            }

            $count = 0;
            foreach ($preview['selected'] as $item) {
                if ($item['existing'] !== null) {
                    continue;
                }
                $enrollment = Enrollment::create([
                    'student_id' => $item['student_id'], 'group_id' => $item['group_id'],
                    'academic_year_id' => $destination->id, 'status' => 'active',
                ]);
                $transfer = ['annual_result_id' => $item['id'], 'enrollment_id' => $enrollment->id, 'created_at' => now()];
                $id = DB::table('promotion_transfers')->insertGetId($transfer);
                AuditOperation::record('promotion_transfers', $id, 'promote', null, $transfer,
                    $destination, $item['groups']->get($item['group_id']));
                $count++;
            }

            return $count;
        });
    }

    private function check(string $current, string $submitted): void
    {
        if (! hash_equals($current, $submitted)) {
            $this->invalid('version', 'Los datos cambiaron. Vuelve a abrir la vista previa antes de confirmar.');
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
