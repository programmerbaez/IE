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
use App\Services\AcademicClosing;
use App\Services\AnnualResults;
use App\Services\AuditOperation;
use App\Services\GroupReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnnualWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function fixture(array $grades = [4, 3.5, 4.5, 5], int $level = 5): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $year = AcademicYear::factory()->create(['year' => 2130]);
        $periods = collect([20, 20, 30, 30])->map(fn (int $weight, int $index): Period => Period::factory()
            ->for($year)->create(['name' => 'Período '.($index + 1), 'number' => $index + 1, 'weight' => $weight]));
        [$group, $plan, $assignment] = $this->course($year, $level);
        $enrollment = $this->enroll($group, $plan, $periods, $grades);

        return [$admin, $year, $periods, $group, $plan, $enrollment, $assignment];
    }

    private function course(AcademicYear $year, int $level): array
    {
        $grade = Grade::where('numeric_level', $level)->firstOrFail();
        $group = Group::factory()->for($year)->for($grade)->create();
        $plan = YearSubject::factory()->create([
            'academic_year_id' => $year->id, 'grade_id' => $grade->id,
            'subject_name' => 'Matemática histórica '.$level, 'area_name' => 'Matemáticas',
        ]);
        $assignment = TeachingAssignment::factory()->for($group)->for($plan->subject)->create();

        return [$group, $plan, $assignment];
    }

    private function enroll(Group $group, YearSubject $plan, Collection $periods, array $grades, string $status = 'active'): Enrollment
    {
        $enrollment = Enrollment::factory()->for($group)->create(['status' => $status]);
        foreach ($grades as $index => $grade) {
            Score::factory()->for($enrollment)->for($periods[$index])->for($plan->subject)->create(['numeric_score' => $grade, 'absences' => 0]);
        }

        return $enrollment;
    }

    private function configure(User $admin, AcademicYear $year, array $overrides = []): void
    {
        $defaults = [
            'minimum' => '3.0', 'precision' => 2, 'allowed_failed' => 0, 'basic' => '3.0', 'high' => '4.0', 'superior' => '4.6',
            'recovery_mode' => 'highest', 'recovery_minimum' => '1.0', 'recovery_attempts' => 2, 'exceptions_enabled' => true,
            'version' => app(AnnualResults::class)->sign([$year->id, $year->assessmentPolicy()]),
        ];
        $this->actingAs($admin)->post(route('annual.policy', $year), $overrides + $defaults)->assertSessionHasNoErrors()->assertRedirect();
    }

    private function preview(AcademicYear $year): array
    {
        return app(AnnualResults::class)->preview($year);
    }

    private function decide(User $admin, Enrollment $enrollment, string $outcome, ?string $reason = null): void
    {
        $item = $this->preview($enrollment->academicYear)['items'][$enrollment->id];
        $this->actingAs($admin)->post(route('annual.decide', $enrollment), [
            'outcome' => $outcome, 'reason' => $reason, 'version' => app(AcademicClosing::class)->decisionVersion($item),
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function confirm(User $admin, AcademicYear $year): array
    {
        $payload = ['confirm' => '1', 'version' => $this->preview($year)['signature']];
        $this->actingAs($admin)->post(route('annual.close', $year), $payload)->assertSessionHasNoErrors()->assertRedirect();

        return $payload;
    }

    public function test_weighted_grade_remains_exact_and_uses_configured_rounding(): void
    {
        [$admin, $year, , , $plan, $enrollment] = $this->fixture();
        $this->configure($admin, $year);
        $item = $this->preview($year)['items'][$enrollment->id];
        $this->assertSame(4.35, $item['subjects'][$plan->subject_id]['raw']);
        $this->assertSame(4.35, $item['average']);

        $this->configure($admin, $year, ['precision' => 1, 'annual_minimum' => '4.5']);
        $item = $this->preview($year)['items'][$enrollment->id];
        $this->assertSame(4.35, $item['subjects'][$plan->subject_id]['raw']);
        $this->assertSame(4.4, $item['subjects'][$plan->subject_id]['final']);
        $this->assertSame(4.4, $item['average']);
        $this->assertSame('not_promoted', $item['recommendation']);
        $this->get(route('annual.show', [$year, 'results']))->assertOk()->assertSee('Resultados definitivos')->assertSee('4.4');
        $this->get(route('annual.show', [$year, 'policy']))->assertOk()->assertSee('Criterios institucionales');
    }

    public function test_incomplete_scores_and_invalid_periods_block_closing_instead_of_becoming_zero(): void
    {
        [$admin, $year, $periods, , $plan, $enrollment] = $this->fixture([4, 4, 4]);
        $this->configure($admin, $year);
        $preview = $this->preview($year);
        $item = $preview['items'][$enrollment->id];
        $this->assertNull($item['subjects'][$plan->subject_id]['final']);
        $this->assertSame('pending', $item['recommendation']);
        $this->post(route('annual.decide', $enrollment), [
            'outcome' => 'special', 'reason' => 'Circunstancia informada', 'version' => app(AcademicClosing::class)->decisionVersion($item),
        ])->assertSessionHasErrors('outcome');
        $this->post(route('annual.close', $year), ['confirm' => 1, 'version' => $preview['signature']])->assertSessionHasErrors('close');

        $periods[3]->update(['weight' => 25, 'is_active' => true]);
        $this->assertCount(2, $this->preview($year)['issues']);
        $this->assertNull($year->refresh()->finalized_at);
    }

    public function test_recovery_keeps_original_grades_and_applies_policy_with_teacher_and_audit(): void
    {
        [$admin, $year, , , $plan, $enrollment, $assignment] = $this->fixture([2.5, 2.5, 2.5, 2.5]);
        $this->configure($admin, $year, ['recovery_mode' => 'capped']);
        $item = $this->preview($year)['items'][$enrollment->id];
        $this->assertSame('recovery_pending', $item['recommendation']);
        $subject = $item['subjects'][$plan->subject_id];
        $this->get(route('annual.show', [$year, 'recoveries']))->assertOk()->assertSee('Registrar intento');
        $payload = [
            'subject_id' => $plan->subject_id, 'score' => '4.20', 'performed_on' => now()->toDateString(),
            'observation' => 'Evaluación complementaria',
            'version' => app(AcademicClosing::class)->recoveryVersion($subject, $year->assessmentPolicy()),
        ];
        $this->post(route('annual.recover', $enrollment), $payload)->assertSessionHasNoErrors();
        $this->post(route('annual.recover', $enrollment), $payload)->assertSessionHasErrors();
        $this->assertDatabaseCount('academic_recoveries', 1);
        $this->assertDatabaseHas('academic_recoveries', ['enrollment_id' => $enrollment->id, 'original_score' => 2.5,
            'recovery_score' => 4.2, 'teacher_id' => $assignment->teacher_id, 'passed' => true]);
        $this->assertDatabaseHas('audit_entries', ['entity' => 'academic_recoveries', 'actor_id' => $admin->id]);
        $this->assertSame([2.5, 2.5, 2.5, 2.5], $enrollment->scores()->pluck('numeric_score')->all());
        $item = $this->preview($year)['items'][$enrollment->id];
        $this->assertSame('promoted', $item['recommendation']);
        $this->assertSame(3.0, $item['subjects'][$plan->subject_id]['final']);
    }

    public function test_closure_is_idempotent_blocks_writes_and_preserves_reopened_editions(): void
    {
        [$admin, $year, $periods, , , $enrollment] = $this->fixture();
        $this->configure($admin, $year);
        $this->decide($admin, $enrollment, 'promoted');
        $payload = $this->confirm($admin, $year);
        $this->post(route('annual.close', $year), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('year_closures', 1);
        $this->assertDatabaseCount('annual_results', 1);

        $period = $periods[3]->refresh();
        $edit = $period->only('academic_year_id', 'number', 'weight', 'name') + ['is_active' => true, 'version' => AuditOperation::version($period)];
        $this->post(route('catalog.save', ['periods', $period]), $edit)->assertForbidden();
        $this->post(route('annual.reopen', $year), ['reason' => 'Corrección formal'])->assertForbidden();
        $this->artisan('ie:permiso-reapertura', ['usuario' => $admin->email, '--por' => $admin->email])->assertSuccessful();

        $version = AuditOperation::version($year->refresh());
        $this->actingAs($admin->refresh())->post(route('annual.reopen', $year), ['version' => $version])->assertSessionHasErrors('reason');
        $this->post(route('annual.reopen', $year), ['version' => $version, 'reason' => 'Corrección formal'])->assertSessionHasNoErrors();
        $this->assertNull($year->refresh()->finalized_at);
        $this->assertTrue($year->allowsEditing());
        $this->assertDatabaseHas('audit_entries', ['entity' => 'year_closures', 'action' => 'reopen', 'reason' => 'Corrección formal', 'actor_id' => $admin->id]);
        $this->get(route('annual.history', $enrollment->student_id))->assertOk()->assertSee('Edición conservada tras la reapertura.');
        $this->confirm($admin, $year);
        $this->assertDatabaseCount('annual_results', 2);
    }

    public function test_confirmed_promotion_reuses_students_repeats_failed_grade_and_excludes_withdrawn_and_graduates(): void
    {
        [$admin, $year, $periods, $group, $plan, $promoted] = $this->fixture();
        $failed = $this->enroll($group, $plan, $periods, [2, 2, 2, 2]);
        $retired = $this->enroll($group, $plan, $periods, [2], 'retired');
        [$seniorGroup, $seniorPlan] = $this->course($year, 11);
        $graduate = $this->enroll($seniorGroup, $seniorPlan, $periods, [4, 4, 4, 4]);
        $next = AcademicYear::factory()->create(['year' => 2131]);
        $higher = Group::factory()->for($next)->for(Grade::where('numeric_level', 6)->firstOrFail())->create();
        $same = Group::factory()->for($next)->for($group->grade)->create();
        $this->configure($admin, $year, ['recovery_attempts' => 0]);
        $this->decide($admin, $promoted, 'promoted');
        $this->decide($admin, $failed, 'not_promoted');
        $this->decide($admin, $graduate, 'graduated');
        $this->confirm($admin, $year);
        $results = DB::table('annual_results')->get()->keyBy('enrollment_id');
        $this->assertSame('graduated', $results[$graduate->id]->outcome);
        $this->assertSame('retired', $results[$retired->id]->outcome);
        $previewUrl = route('annual.promotion.preview', [$year, $next]);
        $this->post($previewUrl, ['groups' => [$results[$promoted->id]->id => $same->id]])->assertSessionHasErrors('groups');
        $selected = [$results[$promoted->id]->id => $higher->id, $results[$failed->id]->id => $same->id];
        $preview = $this->post($previewUrl, ['groups' => $selected])->assertOk()->assertSee('Crear matrícula')->viewData('promotion');
        $payload = ['selection_payload' => json_encode($selected), 'version' => $preview['signature'], 'confirm' => 1];

        $url = route('annual.promotion.transfer', [$year, $next]);
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHasNoErrors();

        $this->assertCount(2, Enrollment::whereBelongsTo($next)->get());
        $this->assertDatabaseCount('promotion_transfers', 2);
        $this->assertDatabaseHas('enrollments', ['student_id' => $promoted->student_id, 'group_id' => $higher->id, 'academic_year_id' => $next->id]);
        $this->assertDatabaseHas('enrollments', ['student_id' => $failed->student_id, 'group_id' => $same->id, 'academic_year_id' => $next->id]);
        $this->assertDatabaseMissing('enrollments', ['student_id' => $retired->student_id, 'academic_year_id' => $next->id]);
        $this->get(route('annual.history', $retired->student_id))->assertOk()->assertSee('Retirado')->assertSee('Cierre #');
    }

    public function test_year_curriculum_and_early_period_reports_stay_historical_and_fourth_period_shows_final(): void
    {
        [$admin, $year, $periods, $group, $plan, $enrollment] = $this->fixture();
        $this->configure($admin, $year);
        $this->decide($admin, $enrollment, 'promoted');
        $this->confirm($admin, $year);
        $future = AcademicYear::factory()->create(['year' => 2131]);
        $plan->subject->update(['name' => 'Nombre del catálogo vigente']);
        YearSubject::factory()->create([
            'academic_year_id' => $future->id, 'grade_id' => $group->grade_id,
            'subject_id' => $plan->subject_id, 'subject_name' => 'Plan del año nuevo', 'weekly_hours' => 8,
        ]);

        $service = app(GroupReport::class);
        $early = view('ie.report', $service->prepare($group, $periods[0]))->render();
        $final = view('ie.report', $service->prepare($group, $periods[3]))->render();
        $this->assertStringContainsString('Matemática histórica 5', $early);
        $this->assertStringNotContainsString('Plan del año nuevo', $early);
        $this->assertStringNotContainsString('Definitiva', $early);
        $this->assertStringContainsString('Definitiva', $final);
        $this->assertStringContainsString('4.35', $final);
        $this->get(route('reports.download', [$group, $periods[3], $enrollment]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_exceptional_decisions_require_reason_and_are_audited(): void
    {
        [$admin, $year, , , , $enrollment] = $this->fixture();
        $this->configure($admin, $year, ['areas' => 'Matemáticas = 4.5', 'exceptions_enabled' => false]);
        $item = $this->preview($year)['items'][$enrollment->id];
        $this->assertSame('not_promoted', $item['recommendation']);
        $this->post(route('annual.decide', $enrollment), [
            'outcome' => 'special', 'reason' => 'Decisión del comité académico', 'version' => app(AcademicClosing::class)->decisionVersion($item),
        ])->assertSessionHasErrors('outcome');
        $this->configure($admin, $year, ['areas' => 'Matemáticas = 4.5']);
        $item = $this->preview($year)['items'][$enrollment->id];
        $this->post(route('annual.decide', $enrollment), [
            'outcome' => 'special', 'version' => app(AcademicClosing::class)->decisionVersion($item),
        ])->assertSessionHasErrors('reason');

        $this->decide($admin, $enrollment, 'special', 'Decisión del comité académico');
        $this->confirm($admin, $year);
        $this->assertDatabaseHas('annual_results', ['enrollment_id' => $enrollment->id, 'outcome' => 'special']);
        $this->assertDatabaseHas('audit_entries', ['entity' => 'promotion_decisions', 'entity_id' => $enrollment->id,
            'reason' => 'Decisión del comité académico', 'actor_id' => $admin->id]);
    }
}
