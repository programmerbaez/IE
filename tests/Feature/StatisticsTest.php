<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Group;
use App\Models\Period;
use App\Models\Score;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Models\YearSubject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function setupScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $year = AcademicYear::factory()->create(['year' => 2172]);
        $grade = Grade::where('numeric_level', 1)->firstOrFail();
        $group = Group::factory()->for($year)->for($grade)->create();
        $assignment = TeachingAssignment::factory()->for($group)->create();
        YearSubject::factory()->create(['academic_year_id' => $year->id, 'grade_id' => $grade->id, 'subject_id' => $assignment->subject_id, 'weekly_hours' => 1, 'area_name' => 'Área de prueba']);
        $period = Period::factory()->for($year)->create(['number' => 2, 'is_active' => true]);
        $previous = Period::factory()->for($year)->create(['number' => 1]);
        $students = Enrollment::factory()->count(3)->for($group)->create();
        foreach ([[0, $period, 4.8], [1, $period, 2.4], [0, $previous, 4.8], [1, $previous, 4.5]] as [$index,$item,$value]) {
            Score::factory()->for($students[$index])->for($item)->for($assignment->subject)->create(['numeric_score' => $value, 'absences' => 0]);
        }
        DB::table('annual_policies')->insert(['academic_year_id' => $year->id, 'settings' => json_encode([
            'minimum' => 3.5, 'scale' => ['basic' => 3.5, 'high' => 4.0, 'superior' => 4.9],
        ])]);

        return [$admin, $year, $group, $assignment, $period, $students];
    }

    public function test_calculates_average_coverage_and_approval_without_filling_missing_scores(): void
    {
        [$admin,$year,$group,$assignment,$period,$students] = $this->setupScope();
        $students[2]->update(['status' => 'retired']);
        $url = route('statistics.index', ['year' => $year->id, 'period' => $period->id, 'group' => $group->id]);
        $result = $this->actingAs($admin)->get($url)->assertOk()->assertSee('Resultados parciales')->viewData('summary');
        $this->assertSame(3, $result['grades']->expected);
        $this->assertSame(2, $result['grades']->recorded);
        $this->assertSame(3.6, round($result['grades']->average, 2));
        $this->assertSame(1, $result['grades']->approved);
        $this->assertSame(1, $result['counts']->retired);
        $this->assertSame(['Bajo' => 1, 'Básico' => 0, 'Alto' => 1, 'Superior' => 0], $result['distribution']);

        $active = $this->get($url.'&status=active&area='.rawurlencode('Área de prueba'))->assertOk()->viewData('summary');
        $this->assertSame(2, $active['grades']->expected);
        $this->assertSame(0, $active['counts']->retired);
        $empty = $this->get($url.'&subject=999999')->assertOk()->viewData('summary');
        $this->assertSame(0, $empty['grades']->expected);
        $this->assertNull($empty['grades']->average);
        $this->assertNull($empty['promotion']);
    }

    public function test_teacher_access_is_scoped_to_assignments_even_for_exports_and_followups(): void
    {
        [$admin,$year,$group,$assignment,$period,$students] = $this->setupScope();
        $params = ['year' => $year->id, 'period' => $period->id, 'group' => $group->id, 'subject' => $assignment->subject_id];
        $teacher = $assignment->teacher->user;
        $this->actingAs($teacher)->get(route('statistics.index', $params))->assertOk()->assertSee('Estadísticas docentes');
        $this->get(route('statistics.export', ['csv', ...$params, 'report' => 'promotion']))->assertForbidden();
        $this->post(route('statistics.configure', $year), ['low_scores' => 1])->assertForbidden();

        $this->actingAs(User::factory()->create());
        $this->get(route('statistics.index', $params))->assertForbidden();
        $this->get(route('statistics.export', ['csv', ...$params]))->assertForbidden();
        $this->post(route('statistics.follow', [$students[0]->id, 'low', ...$params]), ['followup_status' => 'tracking'])->assertForbidden();
    }

    public function test_configured_alerts_explain_conditions_and_save_audited_followup(): void
    {
        [$admin,$year,$group,$assignment,$period,$students] = $this->setupScope();
        $params = ['year' => $year->id, 'period' => $period->id];
        $this->actingAs($admin);
        $this->get(route('statistics.index', $params))->assertOk()->assertSee('No hay alertas');
        $this->post(route('statistics.configure', $year), ['low_scores' => 1, 'failed_threshold' => 1, 'pending_threshold' => 1, 'decline_threshold' => '1.5'])
            ->assertSessionHasNoErrors();
        $result = $this->get(route('statistics.index', $params))->assertOk()->viewData('summary');
        $rules = $result['alerts']->getCollection()->pluck('rule')->sort()->values()->all();
        $this->assertSame(['decline', 'failed', 'low', 'pending'], $rules);
        $this->post(route('statistics.follow', [$students[1]->id, 'decline', ...$params]), ['followup_status' => 'tracking', 'observation' => 'Acompañamiento programado'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academic_followups', ['enrollment_id' => $students[1]->id, 'rule' => 'decline', 'status' => 'tracking', 'responsible_id' => $admin->id]);
        $this->assertDatabaseHas('audit_entries', ['entity' => 'academic_followups', 'actor_id' => $admin->id, 'period_id' => $period->id]);
        $this->get(route('statistics.index', $params))->assertOk()->assertSee('Acompañamiento programado');
    }

    public function test_attendance_keeps_modalities_separate_and_withholds_incomplete_percentages(): void
    {
        [$admin,$year,$group,$assignment,$period,$students] = $this->setupScope();
        $today = today()->toDateString();
        DB::table('attendance_period_rules')->insert(['period_id' => $period->id, 'starts_on' => $today, 'ends_on' => $today,
            'daily_enabled' => true, 'class_enabled' => true, 'source' => 'class', 'absence_states' => '["absent"]']);
        $this->actingAs($admin)->post(route('statistics.configure', $year), ['low_scores' => 0, 'absence_threshold' => 1])->assertSessionHasNoErrors();
        foreach ([null, $assignment->subject_id] as $subject) {
            $this->post(route('attendance.start', $group), ['period_id' => $period->id, 'day' => $today, 'slot' => 1, 'subject_id' => $subject])->assertSessionHasNoErrors();
            $session = DB::table('attendance_sessions')->where('group_id', $group->id)->max('id');
            $rows = [$students[0]->id => ['status' => 'absent', 'revision' => 0], $students[1]->id => ['status' => 'present', 'revision' => 0]];
            if ($subject) {
                $rows[$students[2]->id] = ['status' => 'present', 'revision' => 0];
            }
            $this->putJson(route('attendance.save', [$group, $session]), ['rows' => $rows])->assertOk();
        }
        $url = route('statistics.index', ['year' => $year->id, 'period' => $period->id]);
        $result = $this->get($url)->assertOk()->viewData('summary');
        $units = $result['attendance']->keyBy('unit');
        $this->assertSame(66.7, $units['Clases']->percentage);
        $this->assertNull($units['Jornadas']->percentage);
        $teacher = $this->actingAs($assignment->teacher->user)->get($url)->assertOk()->viewData('summary');
        $this->assertSame(['Clases'], $teacher['attendance']->pluck('unit')->all());
    }

    public function test_aggregated_exports_omit_names_and_annual_rates_use_closed_snapshot(): void
    {
        [$admin,$year,$group,$assignment,$period,$students] = $this->setupScope();
        $year->update(['finalized_at' => now()]);
        $closure = DB::table('year_closures')->insertGetId(['academic_year_id' => $year->id, 'closed_by' => $admin->id,
            'closed_at' => now(), 'settings' => '{}', 'periods' => '[]']);
        foreach (['promoted', 'not_promoted', 'special'] as $index => $outcome) {
            DB::table('annual_results')->insert(['year_closure_id' => $closure, 'enrollment_id' => $students[$index]->id, 'outcome' => $outcome,
                'snapshot' => json_encode(['subjects' => [$assignment->subject_id => ['subject_id' => $assignment->subject_id, 'final' => $index === 1 ? 2 : 4, 'passed' => $index !== 1]]])]);
        }
        $params = ['year' => $year->id, 'period' => $period->id];
        $result = $this->actingAs($admin)->get(route('statistics.index', $params))->assertOk()->viewData('summary');
        $this->assertSame(50.0, $result['promotion']['rate']);
        $this->assertSame(66.7, $result['promotion']['approval']);
        $csv = $this->get(route('statistics.export', ['csv', ...$params, 'report' => 'groups']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Promedio', $csv);
        $this->assertStringNotContainsString($students[0]->student->display_name, $csv);
        $this->get(route('statistics.export',['pdf', ...$params, 'report' => 'promotion']))->assertOk()->assertHeader('Content-Type','application/pdf');
    }
}
