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
use App\Services\AttendanceSummary;
use App\Services\GroupReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function attendance(string $source = 'class'): array
    {
        $year = AcademicYear::factory()->create(['year' => 2140]);
        $period = Period::factory()->for($year)->create(['is_active' => true]);
        $group = Group::factory()->for($year)->for(Grade::where('numeric_level', 1)->firstOrFail())->create();
        $teaching = TeachingAssignment::factory()->for($group)->create();
        $group->update(['director_teacher_id' => $teaching->teacher_id]);
        YearSubject::factory()->create(['academic_year_id' => $year->id, 'grade_id' => $group->grade_id, 'subject_id' => $teaching->subject_id]);
        $earlier = now()->subDays(6);
        $students = Enrollment::factory()->count(2)->for($group)->create(['created_at' => $earlier, 'updated_at' => $earlier]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('attendance.configure', $period), [
            'starts_on' => today()->subDays(5)->toDateString(), 'ends_on' => today()->addDay()->toDateString(),
            'daily_enabled' => 1, 'class_enabled' => 1, 'source' => $source,
            'absence_states' => ['absent'], 'alert_threshold' => 1, 'reason' => 'Criterios aprobados',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return [$admin, $group, $period, $teaching, $students];
    }

    private function start(User $actor, Group $group, Period $period, ?int $subject = null, ?string $day = null, int $slot = 1): int
    {
        $response = $this->actingAs($actor)->post(route('attendance.start', $group), [
            'period_id' => $period->id, 'subject_id' => $subject, 'day' => $day ?? today()->toDateString(), 'slot' => $slot,
        ]);
        $response->assertRedirect()->assertSessionHasNoErrors();

        return (int) basename($response->headers->get('Location'));
    }

    private function row(string $status, int $revision = 0): array
    {
        return ['status' => $status, 'revision' => $revision];
    }

    public function test_individual_and_batch_save_keep_unrecorded_students_pending_and_prevent_duplicates(): void
    {
        [$admin, $group, $period, $teaching, $students] = $this->attendance();
        $this->actingAs($admin)->get(route('attendance.index'))->assertOk();
        $this->get(route('attendance.settings'))->assertOk()->assertSee('Configuración de asistencia');
        $teacher = $teaching->teacher->user;
        $this->actingAs($teacher)->get(route('attendance.group', $group))->assertOk()->assertSee('Abrir planilla');
        $session = $this->start($teacher, $group, $period, $teaching->subject_id);
        $this->assertSame($session, $this->start($teacher, $group, $period, $teaching->subject_id));
        $daily = $this->start($teacher, $group, $period);
        $this->assertSame($daily, $this->start($teacher, $group, $period));
        $this->get(route('attendance.sheet', [$group, $session]))->assertOk()->assertSee('Marcar todos como presentes');
        $url = route('attendance.save', [$group, $session]);

        $this->putJson($url, ['rows' => [$students[0]->id => $this->row('present')]])
            ->assertOk()->assertJsonPath('revisions.'.$students[0]->id, 1);
        $this->assertDatabaseHas('attendance_marks', ['attendance_session_id' => $session, 'enrollment_id' => $students[1]->id, 'status' => 'pending']);
        $this->putJson($url, ['rows' => [$students[0]->id => $this->row('present', 1), $students[1]->id => $this->row('late')]])->assertOk();

        $this->assertDatabaseHas('attendance_marks', ['attendance_session_id' => $session, 'enrollment_id' => $students[1]->id, 'status' => 'late', 'recorded_by' => $teacher->id]);
        $this->assertSame(2, DB::table('attendance_marks')->where('attendance_session_id', $session)->count());
        $this->assertDatabaseHas('audit_entries', ['entity' => 'attendance_sessions', 'entity_id' => $session, 'actor_id' => $teacher->id, 'batch_size' => 2]);
    }

    public function test_assignment_authorization_and_academic_close_apply_to_all_writes(): void
    {
        [$admin, $group, $period, $teaching, $students] = $this->attendance();
        $director = $teaching->teacher->user;
        $otherSubject = TeachingAssignment::factory()->for($group)->create();
        $session = $this->start($director, $group, $period, $teaching->subject_id);
        $daily = $this->start($director, $group, $period);
        $this->actingAs($otherSubject->teacher->user)->get(route('attendance.sheet', [$group, $session]))->assertForbidden();
        $this->get(route('attendance.sheet', [$group, $daily]))->assertForbidden();
        $this->get(route('attendance.justifications', $group))->assertForbidden();
        $this->post(route('attendance.start', $group), [
            'period_id' => $period->id, 'day' => today()->toDateString(), 'slot' => 2, 'subject_id' => $teaching->subject_id,
        ])->assertForbidden();

        $period->update(['is_active' => false]);
        $url = route('attendance.save', [$group, $session]);
        $this->actingAs($director)->putJson($url, ['rows' => [$students[0]->id => $this->row('absent')]])->assertForbidden();
        $this->get(route('attendance.sheet', [$group, $session]))->assertOk()->assertSee('Solo lectura');
        $period->update(['is_active' => true]);
        $group->academicYear->update(['finalized_at' => now()]);
        $this->actingAs($admin)->putJson($url, ['rows' => [$students[0]->id => $this->row('absent')], 'reason' => 'Prueba de bloqueo'])->assertForbidden();
    }

    public function test_corrections_require_reason_audit_the_difference_and_reject_stale_rows(): void
    {
        [, $group, $period, $teaching, $students] = $this->attendance();
        $teacher = $teaching->teacher->user;
        $session = $this->start($teacher, $group, $period, $teaching->subject_id, today()->subDay()->toDateString());
        $url = route('attendance.save', [$group, $session]);
        $key = $students[0]->id;
        $this->putJson($url, ['rows' => [$key => $this->row('absent')]])->assertOk();
        $this->putJson($url, ['rows' => [$key => $this->row('present', 1)]])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->putJson($url, ['rows' => [$key => $this->row('present', 1)], 'reason' => 'Confirmación del docente'])->assertOk();
        $this->putJson($url, ['rows' => [$key => $this->row('late', 1)], 'reason' => 'Formulario antiguo'])->assertConflict();
        $this->assertDatabaseHas('attendance_marks', ['attendance_session_id' => $session, 'enrollment_id' => $key, 'status' => 'present', 'revision' => 2]);
        $entry = DB::table('audit_entries')->where('entity', 'attendance_sessions')->where('reason', 'Confirmación del docente')->sole();
        $this->assertSame('Ausente sin justificación', json_decode($entry->before_values, true)["Matrícula #{$key}"]);
        $this->assertSame('Presente', json_decode($entry->after_values, true)["Matrícula #{$key}"]);
    }

    public function test_approval_uses_private_optional_evidence_without_changing_the_original_mark(): void
    {
        Storage::fake('local');
        [$admin, $group, $period, $teaching, $students] = $this->attendance();
        $director = $teaching->teacher->user;
        $session = $this->start($director, $group, $period, $teaching->subject_id);
        $this->putJson(route('attendance.save', [$group, $session]), ['rows' => [$students[0]->id => $this->row('absent')]])->assertOk();
        $url = route('attendance.justify', $group);
        $date = today()->toDateString();
        $data = ['period_id' => $period->id, 'starts_on' => $date, 'ends_on' => $date, 'reason' => 'Situación familiar'];
        $this->post($url, $data + ['enrollment_id' => $students[0]->id, 'evidence' => UploadedFile::fake()->create('justificacion.pdf', 20, 'application/pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $data + ['enrollment_id' => $students[1]->id])->assertRedirect()->assertSessionHasNoErrors();
        $proof = DB::table('attendance_justifications')->where('enrollment_id', $students[0]->id)->sole();
        Storage::disk('local')->assertExists($proof->attachment);
        $attachment = route('attendance.attachment', [$group, $proof->id]);
        $this->get($attachment)->assertForbidden();
        $this->actingAs($admin)->get($attachment)->assertOk()->assertDownload('justificacion-'.$proof->id.'.pdf');
        $this->post(route('attendance.review', [$group, $proof->id]), ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendance_justifications', ['id' => $proof->id, 'reviewed_by' => $admin->id, 'status' => 'approved']);
        $this->assertDatabaseHas('attendance_marks', ['attendance_session_id' => $session, 'enrollment_id' => $students[0]->id, 'status' => 'absent']);

        $summary = app(AttendanceSummary::class);
        $context = $summary->context([$period->id], [$students[0]->id]);
        $this->assertSame(0, $summary->count($context, $students[0]->id, $period->id, $teaching->subject_id, 5));
        $this->get(route('attendance.justifications', $group))->assertOk()->assertSee('Aprobada');
    }

    public function test_indicators_respect_modality_pending_rows_calendar_and_official_source(): void
    {
        [$admin, $group, $period, $teaching, $students] = $this->attendance();
        $day = today()->subDay()->toDateString();
        $class = $this->start($admin, $group, $period, $teaching->subject_id, $day);
        $daily = $this->start($admin, $group, $period, null, $day);
        foreach ([$class, $daily] as $session) {
            $this->putJson(route('attendance.save', [$group, $session]), ['rows' => [$students[0]->id => $this->row('absent')]])->assertOk();
        }
        $enrollment = $students[0];
        $score = Score::factory()->for($enrollment)->for($period)->for($teaching->subject)->create(['absences' => 9]);
        $report = app(GroupReport::class)->prepare($group, $period);
        $this->assertSame(1, $report['reports'][$enrollment->id]['absence_by_subject'][$teaching->subject_id]);
        $this->assertNull($report['reports'][$enrollment->id]['daily_absences']);
        $this->assertSame(9, $score->refresh()->absences);
        $response = $this->get(route('attendance.report', [$group, 'period_id' => $period->id, 'day' => $day]))->assertOk();
        $items = collect($response->viewData('items'));
        $studentsOk = $items->where('enrollment_id', $enrollment->id);
        $this->assertSame([0.0, 0.0], $studentsOk->pluck('percentage')->values()->all());
        $this->assertSame([null, null], $items->where('enrollment_id', $students[1]->id)->pluck('percentage')->values()->all());

        $this->post(route('attendance.adjust', $group), [
            'enrollment_id' => $enrollment->id, 'period_id' => $period->id, 'subject_id' => $teaching->subject_id,
            'delta' => 2, 'reason' => 'Corrección institucional comprobada',
        ])->assertSessionHasNoErrors();
        $report = app(GroupReport::class)->prepare($group, $period);
        $this->assertSame(3, $report['reports'][$enrollment->id]['absence_by_subject'][$teaching->subject_id]);
        $periodReport = $this->get(route('attendance.report', [$group, 'period_id' => $period->id, 'recurrent' => 1]))
            ->assertOk()->viewData('items');
        $this->assertSame(3, $periodReport[$enrollment->id.':'.$teaching->subject_id]['official']);
        $this->assertArrayNotHasKey($students[1]->id.':'.$teaching->subject_id, $periodReport);
        $this->assertSame(9, $score->refresh()->absences);

        $this->get(route('attendance.pdf', [$group, 'period_id' => $period->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $csv = $this->get(route('attendance.csv', [$group, 'period_id' => $period->id]))->assertOk()->streamedContent();
        $this->assertStringContainsString('jornadas', $csv);
        $this->assertStringContainsString('clases', $csv);
        $this->post(route('attendance.day-off', $period), ['day' => $day, 'cancel' => 1, 'label' => 'Jornada cancelada'])->assertSessionHasNoErrors();
        $this->putJson(route('attendance.save', [$group, $class]), ['rows' => [$enrollment->id => $this->row('present', 1)]])->assertForbidden();
        $empty = $this->get(route('attendance.report', [$group, 'period_id' => $period->id]))->assertOk()->viewData('items');
        $this->assertSame([], $empty);
    }

    public function test_group_membership_is_verified_on_the_actual_date_after_transfer_and_withdrawal(): void
    {
        [$admin, $group, $period, , $students] = $this->attendance();
        $yesterday = today()->subDay()->toDateString();
        $destination = Group::factory()->for($group->academicYear)->for($group->grade)->create(['code' => '199']);
        $students[0]->update(['group_id' => $destination->id]);
        $students[1]->update(['status' => 'retired']);
        $old = $this->start($admin, $group, $period, null, $yesterday);
        $current = $this->start($admin, $destination, $period);
        $this->assertDatabaseHas('attendance_marks', ['attendance_session_id' => $old, 'enrollment_id' => $students[0]->id]);
        $this->assertDatabaseHas('attendance_marks', ['attendance_session_id' => $old, 'enrollment_id' => $students[1]->id]);
        $this->assertDatabaseMissing('attendance_marks', ['attendance_session_id' => $current, 'enrollment_id' => $students[1]->id]);
        $this->putJson(route('attendance.save', [$destination, $current]), ['rows' => [$students[1]->id => $this->row('present')]])->assertUnprocessable();
        $this->post(route('attendance.start', $destination), ['period_id' => $period->id, 'day' => $yesterday, 'slot' => 1])
            ->assertSessionHasErrors('day');
    }

    public function test_new_grades_in_derived_periods_do_not_store_calculated_or_unreported_manual_absences(): void
    {
        [, $group, $period, $teaching, $students] = $this->attendance('daily');
        $this->actingAs($teaching->teacher->user)->putJson(route('sheets.update', [$teaching, $period]), [
            'rows' => [$students[0]->id => ['numeric_score' => '4.5', 'revision' => 0]],
        ])->assertOk();
        $this->assertDatabaseHas('scores', [
            'enrollment_id' => $students[0]->id, 'period_id' => $period->id, 'absences' => 0, 'manual_absences_recorded' => false,
        ]);
        $this->get(route('sheets.show', [$teaching, $period]))->assertOk()->assertSee('Jornadas')->assertSee('Pendiente');
        $this->assertSame($group->id, $teaching->group_id);
    }
}
