<?php

namespace Tests\Feature;

use App\Models\DirectorObservation;
use App\Models\Group;
use App\Models\Period;
use App\Models\Score;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AcademicCatalog;
use App\Services\AuditOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_administrator_can_open_catalogs_and_provision_a_teacher(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get(route('dashboard'))->assertOk()->assertSee('Gestión académica');
        foreach (array_keys(AcademicCatalog::SECTIONS) as $section) {
            $this->get(route('catalog.index', $section))->assertOk();
        }

        $data = [
            'name' => 'Profesora de Prueba', 'email' => 'nueva@ie.test', 'specialty' => 'Tecnología',
            'title' => 'Licenciada', 'password' => 'Una-clave-local-123', 'is_active' => '1',
        ];
        $this->post(route('catalog.save', 'teachers'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $user = User::where('email', $data['email'])->firstOrFail();
        $this->assertSame('Tecnología', $user->teacher->specialty);
        $this->get(route('catalog.index', ['teachers', $user]))->assertOk()->assertSee($data['email']);
    }

    public function test_administrator_can_rebalance_period_weights_atomically(): void
    {
        $year = Period::firstOrFail()->academicYear;
        $url = route('catalog.weights', $year);
        $version = AuditOperation::version(...$year->periods()->orderBy('number')->get());
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->post($url, ['version' => $version, 'weights' => [1 => 20, 2 => 20, 3 => 20, 4 => 20]])->assertSessionHasErrors('weights');
        $this->assertSame([25, 25, 25, 25], $year->periods()->orderBy('number')->pluck('weight')->all());
        $this->post($url, ['version' => $version, 'weights' => [1 => 20, 2 => 20, 3 => 30, 4 => 30]])->assertSessionHasNoErrors();
        $this->assertSame([20, 20, 30, 30], $year->periods()->orderBy('number')->pluck('weight')->all());
    }

    public function test_annual_grades_show_the_simple_average_only_for_complete_subjects(): void
    {
        $group = Group::where('code', '1001')->firstOrFail();
        $assignment = $group->assignments()->firstOrFail();
        $enrollment = $group->enrollments()->firstOrFail();
        $url = route('sheets.show', [$assignment, 'annual' => 1]);
        $this->actingAs($assignment->teacher->user);
        $this->get(route('sheets.show', $assignment))->assertOk()->assertSee('Todo el año');
        $this->get($url)->assertOk()->assertSee('Pendiente')->assertDontSee('Guardar cambios')
            ->assertViewHas('annualRows', fn (array $rows): bool => count($rows) === $group->enrollments()->count()
                && collect($rows)->pluck('average')->unique()->all() === [null]);

        foreach ($group->academicYear->periods as $period) {
            Score::updateOrCreate([
                'enrollment_id' => $enrollment->id, 'subject_id' => $assignment->subject_id, 'period_id' => $period->id,
            ], ['numeric_score' => [1 => 2.1, 2 => 3.2, 3 => 4.3, 4 => 5.0][$period->number]]);
        }
        $this->get($url)->assertOk()->assertSeeTextInOrder(['P1', 'P2', 'P3', 'P4', '2.1', '3.2', '4.3', '5.0', '14.6', '3.65']);
        $other = TeachingAssignment::where('teacher_id', '!=', $assignment->teacher_id)->firstOrFail();
        $this->get(route('sheets.show', [$other, 'annual' => 1]))->assertForbidden();

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('direction.show', [$group, 'annual' => 1]))->assertOk()
            ->assertSee($assignment->subject->name)->assertSeeText('3.65')->assertSeeText('Pendiente');
    }

    public function test_teacher_can_save_rows_only_for_assigned_group_and_open_period(): void
    {
        $juan = User::where('email', 'juan@ie.test')->firstOrFail();
        $group = Group::where('code', '1001')->firstOrFail();
        $assignment = $group->assignments()->where('teacher_id', $juan->teacher->id)->firstOrFail();
        $period = Period::where('is_active', true)->firstOrFail();
        $students = $group->enrollments()->limit(2)->pluck('id');
        $otherStudent = Group::where('code', '501')->firstOrFail()->enrollments()->firstOrFail();
        $url = route('sheets.update', [$assignment, $period]);
        $revisions = Score::where('subject_id', $assignment->subject_id)->where('period_id', $period->id)->whereIn('enrollment_id', $students)->pluck('revision', 'enrollment_id');
        $row = ['numeric_score' => '4.6', 'absences' => '2', 'observation' => 'Buen trabajo'];
        $this->actingAs($juan)->get(route('sheets.show', [$assignment, $period]))->assertOk()->assertSee('Guardar cambios');
        $firstSave = $this->putJson($url, ['rows' => [$students[0] => $row + ['revision' => $revisions[$students[0]]]]])->assertOk();
        $firstRow = $row + ['revision' => $firstSave->json('revisions.'.$students[0])];
        $this->putJson($url, ['rows' => [$students[0] => $firstRow, $students[1] => $row + ['revision' => $revisions[$students[1]]]]])->assertOk();
        $this->assertDatabaseHas('scores', ['enrollment_id' => $students[1], 'period_id' => $period->id, 'subject_id' => $assignment->subject_id, 'numeric_score' => 4.6, 'absences' => 2]);
        $this->putJson($url, ['rows' => [$students[0] => ['numeric_score' => '4.65'] + $firstRow]])->assertUnprocessable();
        $this->putJson($url, ['rows' => [$students[0] => ['numeric_score' => '1.1'] + $firstRow, $otherStudent->id => $row + ['revision' => 1]]])->assertUnprocessable();
        $this->assertDatabaseHas('scores', ['enrollment_id' => $students[0], 'subject_id' => $assignment->subject_id, 'period_id' => $period->id, 'numeric_score' => 4.6]);
        $this->putJson(route('sheets.update', [$assignment, Period::where('number', 1)->firstOrFail()]), ['rows' => [$students[0] => $firstRow]])->assertForbidden();
        $other = TeachingAssignment::where('teacher_id', '!=', $juan->teacher->id)->firstOrFail();
        $this->get(route('sheets.show', $other))->assertForbidden();
        $this->get(route('catalog.index', 'groups'))->assertForbidden();
    }

    public function test_director_can_record_behavior_and_download_reports_for_own_group(): void
    {
        $group = Group::where('code', '1001')->firstOrFail();
        $period = Period::where('is_active', true)->firstOrFail();
        $enrollment = $group->enrollments()->firstOrFail();
        $other = Group::where('code', '501')->firstOrFail()->enrollments()->firstOrFail();
        $this->actingAs($group->directorTeacher->user);
        $this->get(route('direction.show', [$group, $period]))->assertOk()->assertSee('Boletines del grupo');
        $this->putJson(route('direction.update', [$group, $period]), ['rows' => [$enrollment->id => [
            'behavior_score' => '4.5', 'general_observation' => 'Buen desempeño.',
            'revision' => DirectorObservation::whereBelongsTo($enrollment)->whereBelongsTo($period)->value('revision'),
        ]]])->assertOk();
        $this->assertDatabaseHas('director_observations', ['enrollment_id' => $enrollment->id, 'period_id' => $period->id, 'behavior_score' => 4.5]);
        foreach ([[$group, $period, $enrollment], [$group, $period]] as $parameters) {
            $response = $this->get(route('reports.download', $parameters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
        $this->get(route('reports.download', [$group, $period, $other]))->assertNotFound();
        $this->actingAs(User::where('email', 'diego@ie.test')->firstOrFail())
            ->get(route('reports.download', [$group, $period]))->assertForbidden();
    }
}
