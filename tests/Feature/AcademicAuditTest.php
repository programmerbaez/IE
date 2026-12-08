<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AuditEntry;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Group;
use App\Models\Period;
use App\Models\Score;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AuditOperation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AcademicAuditTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    /** @return array{TeachingAssignment, Period, Score, User} */
    private function sheet(): array
    {
        $group = Group::factory()->for(Grade::where('numeric_level', 1)->firstOrFail())->create();
        $assignment = TeachingAssignment::factory()->for($group)->create();
        AcademicYear::where('is_current', true)->update(['is_current' => false]);
        $assignment->group->academicYear->update(['is_current' => true]);
        $period = Period::factory()->for($assignment->group->academicYear)->create(['is_active' => true]);
        $score = $this->score($assignment, $period);

        return [$assignment, $period, $score, $assignment->teacher->user];
    }

    private function score(TeachingAssignment $assignment, Period $period): Score
    {
        $enrollment = Enrollment::factory()->for($assignment->group)->create();

        return Score::factory()->for($enrollment)->for($assignment->subject)->for($period)->create([
            'numeric_score' => 3.1, 'absences' => 1, 'observation' => 'Inicial',
        ])->refresh();
    }

    private function row(Score $score, string $grade = '4.5'): array
    {
        return ['numeric_score' => $grade, 'absences' => 2, 'observation' => 'Revisada', 'revision' => $score->revision];
    }

    public function test_grade_change_preserves_values_and_historical_actor(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $url = route('sheets.update', [$assignment, $period]);

        $this->actingAs($teacher)->putJson($url, ['rows' => [$score->enrollment_id => $this->row($score)]])
            ->assertOk()->assertJsonPath('revisions.'.$score->enrollment_id, 2);

        $entry = AuditEntry::where('actor_id', $teacher->id)->sole();
        $this->assertSame(['update', 'scores', $score->id, $teacher->name], [$entry->action, $entry->entity, $entry->entity_id, $entry->actor_name]);
        $this->assertSame([3.1, 1, 'Inicial'], array_values(array_intersect_key($entry->before_values, array_flip(['numeric_score', 'absences', 'observation']))));
        $this->assertSame([4.5, 2, 'Revisada'], array_values(array_intersect_key($entry->after_values, array_flip(['numeric_score', 'absences', 'observation']))));
        $this->assertSame($assignment->group_id, $entry->group_id);
        $this->assertSame($period->id, $entry->period_id);
        $this->assertDatabaseHas('scores', ['id' => $score->id, 'numeric_score' => 4.5, 'revision' => 2]);
    }

    public function test_batch_audits_new_and_existing_rows_with_one_correlation_and_skips_identical_values(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $newEnrollment = Enrollment::factory()->for($assignment->group)->create();
        $unchanged = $this->score($assignment, $period);
        $url = route('sheets.update', [$assignment, $period]);

        $this->actingAs($teacher)->putJson($url, ['rows' => [
            $score->enrollment_id => $this->row($score),
            $newEnrollment->id => ['revision' => 0] + $this->row($score),
            $unchanged->enrollment_id => ['numeric_score' => '3.1', 'absences' => '1', 'observation' => 'Inicial', 'revision' => $unchanged->revision],
        ]])->assertOk()->assertJsonPath('revisions.'.$unchanged->enrollment_id, 1);

        $entries = AuditEntry::where('actor_id', $teacher->id)->orderBy('id')->get();
        $this->assertSame(['update', 'create'], $entries->pluck('action')->all());
        $this->assertCount(1, $entries->pluck('correlation_id')->unique());
        $this->assertSame([3, 3], $entries->pluck('batch_size')->all());
        $this->assertNull($entries[1]->before_values);
        $this->assertSame($newEnrollment->id, $entries[1]->after_values['enrollment_id']);
    }

    public function test_identical_save_does_not_change_revision_or_create_audit(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $before = AuditEntry::count();

        $this->actingAs($teacher)->putJson(route('sheets.update', [$assignment, $period]), ['rows' => [$score->enrollment_id => [
            'numeric_score' => '3.1', 'absences' => '1', 'observation' => 'Inicial', 'revision' => 1,
        ]]])->assertOk()->assertJsonPath('revisions.'.$score->enrollment_id, 1);

        $this->assertDatabaseCount('audit_entries', $before);
    }

    public function test_failure_to_insert_audit_reverts_batch_and_clears_context(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $second = $this->score($assignment, $period);
        $before = AuditEntry::count();
        DB::unprepared(<<<'SQL'
            CREATE TEMP TRIGGER reject_audit_entry BEFORE INSERT ON audit_entries
            WHEN NEW.entity = 'scores' AND json_extract(NEW.after_values, '$.numeric_score') = 4.9
            BEGIN SELECT RAISE(ABORT, 'Audit write rejected'); END
            SQL);

        try {
            $this->actingAs($teacher)->putJson(route('sheets.update', [$assignment, $period]), ['rows' => [
                $score->enrollment_id => $this->row($score),
                $second->enrollment_id => $this->row($second, '4.9'),
            ]])->assertInternalServerError();
        } finally {
            DB::unprepared('DROP TRIGGER reject_audit_entry');
        }

        $this->assertDatabaseHas('scores', ['id' => $score->id, 'numeric_score' => 3.1, 'revision' => 1]);
        $this->assertDatabaseHas('scores', ['id' => $second->id, 'numeric_score' => 3.1, 'revision' => 1]);
        $this->assertDatabaseCount('audit_entries', $before);
        $this->assertDatabaseCount('audit_operation_context', 0);
    }

    public function test_stale_revision_returns_409_and_preserves_the_other_write_and_whole_batch(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $second = $this->score($assignment, $period);
        $url = route('sheets.update', [$assignment, $period]);
        $this->actingAs($teacher)->putJson($url, ['rows' => [$score->enrollment_id => $this->row($score)]])->assertOk();

        $this->putJson($url, ['rows' => [
            $second->enrollment_id => $this->row($second),
            $score->enrollment_id => $this->row($score, '2.5'),
        ]])->assertConflict()->assertJsonPath('message', 'Otra persona modificó al menos una fila. Recarga la planilla para revisar los cambios. Este envío no se guardó.');

        $this->assertDatabaseHas('scores', ['id' => $score->id, 'numeric_score' => 4.5, 'revision' => 2]);
        $this->assertDatabaseHas('scores', ['id' => $second->id, 'numeric_score' => 3.1, 'revision' => 1]);
        $this->assertCount(1, AuditEntry::where('actor_id', $teacher->id)->get());
    }

    public function test_closing_and_reopening_is_audited_and_consolidated_grades_require_reason(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $admin = User::factory()->create(['role' => 'admin']);
        $next = Period::factory()->for($period->academicYear)->create(['name' => 'Período 2', 'number' => 2]);
        $this->actingAs($admin)->post(route('catalog.save', ['periods', $next]), $this->openPeriod($next->fresh()))->assertSessionHasNoErrors();
        $first = AuditEntry::where('actor_id', $admin->id)->orderBy('id')->get();
        $this->assertSame(['close', 'open'], $first->pluck('action')->all());
        $this->assertSame($first[0]->correlation_id, $first[1]->correlation_id);

        $url = route('catalog.save', ['periods', $period]);
        $data = $this->openPeriod($period->fresh());
        $this->post($url, $data)->assertSessionHasErrors('reason');
        $reason = 'Corrección autorizada por coordinación';
        $this->post($url, $data + ['reason' => $reason])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_entries', ['entity' => 'periods', 'entity_id' => $period->id, 'action' => 'reopen', 'reason' => $reason]);

        $payload = ['rows' => [$score->enrollment_id => $this->row($score)]];
        $url = route('sheets.update', [$assignment, $period]);
        $this->actingAs($teacher)->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->putJson($url, $payload + ['reason' => $reason])->assertOk();
        $this->assertDatabaseHas('audit_entries', ['entity' => 'scores', 'entity_id' => $score->id, 'action' => 'update', 'reason' => $reason]);
    }

    private function openPeriod(Period $period): array
    {
        return [
            ...$period->only('academic_year_id', 'name', 'number', 'weight'),
            'is_active' => true,
            'version' => AuditOperation::version($period),
        ];
    }

    public function test_only_active_administrators_can_read_audit_and_no_write_routes_exist(): void
    {
        $routes = [route('audit.index'), route('audit.export'), route('audit.score', 1), route('audit.score.export', 1)];
        foreach ($routes as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        foreach ([User::factory()->create(), User::factory()->create(['role' => 'admin', 'is_active' => false])] as $user) {
            foreach ($routes as $url) {
                $this->actingAs($user)->get($url)->assertForbidden();
            }
        }

        $this->actingAs(User::factory()->create(['role' => 'admin']))->delete(route('audit.index'))->assertMethodNotAllowed();
        $this->get(route('audit.index'))->assertOk()->assertSee('Auditoría y trazabilidad');
    }

    public function test_persisted_audit_rows_reject_updates_and_deletes(): void
    {
        $entry = AuditEntry::firstOrFail();

        foreach (['update', 'delete'] as $action) {
            try {
                $query = DB::table('audit_entries')->where('id', $entry->id);
                $action === 'update' ? $query->update(['actor_name' => 'Alterado']) : $query->delete();
                $this->fail('El historial permitió una escritura.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Audit entries are read-only', $exception->getMessage());
            }
        }

        $this->assertDatabaseHas('audit_entries', ['id' => $entry->id, 'actor_name' => $entry->actor_name]);
    }

    public function test_actor_history_survives_deactivation_and_deletion_and_csv_escapes_formula_and_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => '=1+1']);
        $reader = User::factory()->create(['role' => 'admin']);
        $url = route('catalog.save', 'years');
        $this->actingAs($admin)->post($url, ['year' => 2101, 'is_current' => true])->assertSessionHasNoErrors();
        $admin->forceFill(['name' => 'Cuenta renombrada', 'is_active' => false])->save();
        $yearId = AcademicYear::where('year', 2101)->value('id');

        $this->actingAs($reader)->get(route('audit.index', ['actor' => $admin->id, 'entity' => 'academic_years', 'action' => 'create']))
            ->assertOk()->assertSee('=1+1')->assertSee('2101');
        $admin->delete();
        $response = $this->get(route('audit.export', ['actor' => $admin->id, 'entity' => 'academic_years', 'action' => 'create']))->assertOk();
        $data = $response->streamedContent();

        $this->assertStringContainsString(",'=1+1,", $data);
        $this->assertStringContainsString('2101', $data);
        $this->assertStringNotContainsString('Cuenta renombrada', $data);
        $this->assertDatabaseHas('audit_entries', [
            'actor_id' => $admin->id, 'actor_name' => '=1+1', 'entity' => 'academic_years', 'entity_id' => $yearId,
        ]);
    }

    public function test_transfer_and_retirement_are_audited_and_filterable_by_previous_group(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $origin = Group::where('code', '101')->firstOrFail();
        $destination = Group::where('code', '102')->firstOrFail();
        $enrollment = Enrollment::factory()->for($origin)->create();
        $save = route('catalog.save', ['enrollments', $enrollment]);
        $input = ['student_id' => $enrollment->student_id, 'group_id' => $destination->id, 'status' => 'active', 'version' => AuditOperation::version($enrollment->fresh())];
        $this->actingAs($admin)->post($save, $input)->assertSessionHasNoErrors();
        $this->post($save, array_replace($input, ['status' => 'retired']))->assertSessionHasErrors('version');
        $this->post($save, array_replace($input, ['status' => 'retired', 'version' => AuditOperation::version($enrollment->fresh())]))->assertSessionHasNoErrors();

        $entries = AuditEntry::where('actor_id', $admin->id)->orderBy('id')->get();
        $this->assertSame(['transfer', 'retire'], $entries->pluck('action')->all());
        $this->assertSame('101', $entries[0]->academic_context['previous_group_code']);
        $this->assertSame('102', $entries[0]->academic_context['group_code']);
        $this->get(route('audit.index', ['group' => $origin->id, 'actor' => $admin->id]))
            ->assertOk()->assertViewHas('entries', fn ($page) => $page->pluck('id')->all() === [$entries[0]->id]);
    }

    public function test_score_history_and_export_remain_scoped_to_one_score(): void
    {
        [$assignment, $period, $score, $teacher] = $this->sheet();
        $other = $this->score($assignment, $period);
        $this->actingAs($teacher)->putJson(route('sheets.update', [$assignment, $period]), ['rows' => [
            $score->enrollment_id => array_replace($this->row($score), ['observation' => 'Observación de la nota seleccionada']),
            $other->enrollment_id => array_replace($this->row($other), ['observation' => 'Observación de otra nota']),
        ]])->assertOk();

        $end = now()->toDateString();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('audit.score', ['scoreId' => $score->id, 'to' => $end, 'period' => $period->id, 'action' => 'update']))
            ->assertOk()->assertSee('Observación de la nota seleccionada')->assertDontSee('Observación de otra nota');
        $csv = $this->get(route('audit.score.export', ['scoreId' => $score->id, 'action' => 'update']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Observación de la nota seleccionada', $csv);
        $this->assertStringNotContainsString('Observación de otra nota', $csv);
    }

    public function test_catalog_snapshots_exclude_credential_changes_and_capture_role_and_activation(): void
    {
        $user = User::factory()->create(['password' => 'sensible-local-2026']);
        $count = AuditEntry::count();
        $user->forceFill(['password' => 'renovada-local-2026', 'remember_token' => 'recordatorio-local'])->save();
        $this->assertDatabaseCount('audit_entries', $count);
        $user->forceFill(['is_active' => false])->save();
        $user->forceFill(['role' => 'admin'])->save();

        $entries = AuditEntry::where('entity', 'users')->where('entity_id', $user->id)->orderBy('id')->get();
        $this->assertSame(['create', 'deactivate', 'role'], $entries->pluck('action')->all());
        $this->assertSame(['name', 'role', 'is_active'], array_keys($entries[2]->after_values));
    }
}
