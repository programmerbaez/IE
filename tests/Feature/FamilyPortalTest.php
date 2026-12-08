<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Group;
use App\Models\Guardian;
use App\Models\Period;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FamilyPortalTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function setupFamily(): array
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $group = Group::where('code', '1001')->firstOrFail();
        $enrollments = $group->enrollments()->limit(3)->get();
        $guardian = Guardian::factory()->create(['user_id' => User::factory()->create(['role' => 'guardian'])->id]);

        return [$admin, $guardian, $enrollments, $group];
    }

    private function link(User $admin, Guardian $guardian, Enrollment $enrollment, array $permissions): int
    {
        $this->actingAs($admin)->post(route('family.admin.link', $guardian), [
            'student_id' => $enrollment->student_id, 'relationship' => 'Representante', 'starts_on' => today()->toDateString(),
            'is_primary' => false, 'permissions' => $permissions, 'reason' => 'Validación institucional',
        ])->assertSessionHasNoErrors();

        return DB::table('guardian_authorizations')->latest('id')->value('id');
    }

    private function useAccount(User $user): self
    {
        return $this->actingAs($user)->withSession(['portal_epoch' => (int) $user->portal_epoch]);
    }

    public function test_staff_provisions_account_and_first_login_requires_new_password(): void
    {
        [$admin,$guardian] = $this->setupFamily();
        $profile = Guardian::factory()->create();
        $issue = $this->actingAs($admin)->post(route('family.admin.guardian.account', $profile), [
            'email' => 'acudiente-pruebas@ie.test', 'confirm' => 1, 'reason' => 'Correo verificado',
        ])->assertOk();
        $temp = $issue->viewData('password');
        $account = $profile->refresh()->user;
        $this->assertSame('guardian', $account->role);
        $this->assertTrue((bool) $account->portal_password_required);
        $this->post(route('logout'));
        $this->post(route('login'), ['email' => $account->email, 'password' => $temp])->assertRedirect(route('family.profile'));
        $this->get(route('family.index'))->assertRedirect(route('family.profile'));
        $this->put(route('family.password'), ['current_password' => $temp, 'password' => 'Nueva-segura!135', 'password_confirmation' => 'Nueva-segura!135'])
            ->assertRedirect(route('family.index'));
        $this->get(route('family.index'))->assertOk()->assertSee('no tiene autorizaciones vigentes');
        $this->get(route('family.admin.index'))->assertForbidden();
    }

    public function test_guardian_reads_multiple_students_only_with_individual_current_authorization(): void
    {
        [$admin,$guardian,$enrollments] = $this->setupFamily();
        $link = $this->link($admin, $guardian, $enrollments[0], ['grades', 'attendance']);
        $this->link($admin, $guardian, $enrollments[1], ['attendance']);
        $user = $guardian->user;
        $this->useAccount($user)->get(route('family.show', $enrollments[0]->student_id))->assertOk()->assertSee('Mis estudiantes');
        $this->get(route('family.show', [$enrollments[1]->student_id, 'attendance']))->assertOk();
        $this->get(route('family.show', [$enrollments[1]->student_id, 'grades']))->assertNotFound();
        $this->get(route('family.show', $enrollments[2]->student_id))->assertNotFound();
        $this->actingAs($admin)->post(route('family.admin.revoke', [$guardian, $link]), ['confirm' => 1, 'reason' => 'Revocación aprobada'])->assertSessionHasNoErrors();
        $this->useAccount($user)->get(route('family.show', $enrollments[0]->student_id))->assertNotFound();
        $this->assertDatabaseHas('audit_entries', ['entity' => 'guardian_authorizations', 'entity_id' => $link, 'action' => 'update']);
        $this->actingAs($admin)->post(route('family.admin.account', $user), ['operation' => 'deactivate', 'confirm' => 1, 'reason' => 'Cierre de acceso'])->assertSessionHasNoErrors();
        $this->useAccount($user->fresh())->get(route('family.index'))->assertForbidden();
    }

    public function test_report_requires_closed_publication_bound_to_student_and_deduplicates_notices(): void
    {
        [$admin,$guardian,$enrollments,$group] = $this->setupFamily();
        $student = $enrollments[0]->student_id;
        $this->link($admin, $guardian, $enrollments[0], ['grades', 'reports']);
        $open = Period::where('academic_year_id', $group->academic_year_id)->where('is_active', true)->firstOrFail();
        $closed = Period::where('academic_year_id', $group->academic_year_id)->where('number', 1)->firstOrFail();
        $closed->update(['consolidated_at' => now()]);
        $this->post(route('family.admin.publish', [$enrollments[0], $open]), ['confirm' => 1, 'pdf' => 1])->assertSessionHasErrors('period');
        $url = route('family.admin.publish', [$enrollments[0], $closed]);
        $this->post($url, ['confirm' => 1, 'pdf' => 1])->assertSessionHasNoErrors();
        $this->post($url, ['confirm' => 1, 'pdf' => 1])->assertSessionHasNoErrors();
        $own = DB::table('portal_publications')->sole();
        $this->post(route('family.admin.publish', [$enrollments[2], $closed]), ['confirm' => 1, 'pdf' => 1])->assertSessionHasNoErrors();
        $other = DB::table('portal_publications')->where('enrollment_id', $enrollments[2]->id)->value('id');
        $this->useAccount($guardian->user)->get(route('family.download', [$student, $own->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('family.download', [$student, $other]))->assertNotFound();
        $url = route('family.read', $student);
        $this->post($url, ['notice' => 'report-'.$own->id])->assertRedirect();
        $this->post($url, ['notice' => 'report-'.$own->id])->assertRedirect();
        $this->assertDatabaseCount('portal_notice_reads', 1);
        $this->actingAs($admin)->post(route('family.admin.withdraw', $own->id), ['confirm' => 1, 'reason' => 'Edición retirada'])->assertSessionHasNoErrors();
        $this->useAccount($guardian->user)->get(route('family.download', [$student, $own->id]))->assertNotFound();
    }

    public function test_student_account_and_segmented_notices_are_private_and_sessions_are_revocable(): void
    {
        [$admin,$guardian,$enrollments,$group] = $this->setupFamily();
        $this->link($admin, $guardian, $enrollments[0], ['announcements']);
        $student = $enrollments[1]->student;
        $account = User::factory()->create(['role' => 'student']);
        DB::table('portal_student_accounts')->insert(['student_id' => $student->id, 'user_id' => $account->id]);
        foreach ([['student', $student->id, 'Aviso privado de otro estudiante'], ['group', $group->id, 'Aviso del grupo autorizado']] as [$audience,$target,$title]) {
            $this->actingAs($admin)->post(route('family.admin.announce'), ['audience' => $audience, 'target_id' => $target, 'confirm' => 1, 'title' => $title, 'body' => 'Información institucional.'])->assertSessionHasNoErrors();
        }
        $this->useAccount($guardian->user)->get(route('family.show', [$enrollments[0]->student_id, 'announcements']))
            ->assertOk()->assertSee('Aviso del grupo autorizado')->assertDontSee('Aviso privado de otro estudiante');
        $this->useAccount($account)->get(route('family.show', [$student->id, 'announcements']))->assertOk()->assertSee('Aviso privado de otro estudiante');
        $this->get(route('family.show', $enrollments[0]->student_id))->assertNotFound();
        $this->actingAs($admin)->post(route('family.admin.account', $account), ['operation' => 'revoke_sessions', 'confirm' => 1, 'reason' => 'Revocación de sesiones'])->assertSessionHasNoErrors();
        $this->actingAs($account->fresh())->withSession(['portal_epoch' => 0])->get(route('family.index'))->assertRedirect(route('login'));
    }

    public function test_schedule_shows_only_published_classes_in_the_authorized_group(): void
    {
        [$admin,$guardian,$enrollments,$group] = $this->setupFamily();
        $this->link($admin, $guardian, $enrollments[0], ['schedule']);
        $assignment = $group->assignments()->firstOrFail();
        $day = today();
        $shift = DB::table('school_shifts')->insertGetId(['academic_year_id' => $group->academic_year_id, 'name' => 'Jornada familiar',
            'days' => json_encode([$day->isoWeekday()]), 'starts' => 480, 'ends' => 660]);
        $block = DB::table('school_blocks')->insertGetId(['school_shift_id' => $shift, 'name' => 'Clase', 'starts' => 480, 'ends' => 540, 'is_break' => false]);
        $room = DB::table('school_rooms')->insertGetId(['academic_year_id' => $group->academic_year_id, 'name' => 'Aula familiar publicada']);
        foreach ([false, true] as $published) {
            $version = DB::table('timetable_versions')->insertGetId(['academic_year_id' => $group->academic_year_id,
                'name' => 'Horario '.$published, 'starts_on' => $day->toDateString(), 'ends_on' => $day->toDateString(), 'hour_minutes' => 60,
                'state' => $published ? 'published' : 'draft', 'published_at' => $published ? now() : null]);
            DB::table('timetable_entries')->insert(['timetable_version_id' => $version, 'assignment_id' => $assignment->id,
                'group_id' => $group->id, 'teacher_id' => $assignment->teacher_id, 'subject_id' => $assignment->subject_id, 'school_block_id' => $block,
                'school_room_id' => $published ? $room : null, 'weekday' => $day->isoWeekday(), 'starts' => 480, 'ends' => 540]);
        }
        $user = $guardian->user;
        $this->useAccount($user)->get(route('family.show', [$enrollments[0]->student_id, 'schedule']))
            ->assertOk()->assertSee('Aula familiar publicada')->assertDontSee('Sin aula asignada');
        $this->get(route('family.show', [$enrollments[1]->student_id, 'schedule']))->assertNotFound();
    }

    public function test_justification_is_pending_private_and_migration_infers_no_permissions(): void
    {
        Storage::fake('local');
        [$admin,$guardian,$enrollments,$group] = $this->setupFamily();
        $this->assertDatabaseHas('guardians', ['legacy_student_id' => $enrollments[0]->student_id, 'user_id' => null]);
        $this->assertDatabaseCount('guardian_authorizations', 0);
        $this->link($admin, $guardian, $enrollments[0], ['attendance', 'justify']);
        $period = Period::where('academic_year_id', $group->academic_year_id)->where('is_active', true)->firstOrFail();
        $date = today()->toDateString();
        $this->useAccount($guardian->user)->post(route('family.justify', $enrollments[0]->student_id), [
            'period_id' => $period->id, 'starts_on' => $date, 'ends_on' => $date, 'reason' => 'Solicitud familiar',
            'evidence' => UploadedFile::fake()->create('evidencia.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $proof = DB::table('attendance_justifications')->sole();
        $this->assertSame('pending', $proof->status);
        Storage::disk('local')->assertExists($proof->attachment);
        $this->get(route('attendance.attachment', [$group, $proof->id]))->assertForbidden();
        $this->get(route('family.show',[$enrollments[0]->student_id, 'attendance']))->assertOk()->assertSee('Pendiente');
        $this->assertDatabaseHas('students',['id' => $enrollments[0]->student_id, 'guardian_name' => Student::findOrFail($enrollments[0]->student_id)->guardian_name]);
    }
}
