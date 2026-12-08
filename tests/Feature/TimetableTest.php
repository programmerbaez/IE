<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Group;
use App\Models\Period;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Models\YearSubject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function setupTimetable(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $year = AcademicYear::factory()->create(['year' => 2170]);
        $grade = Grade::where('numeric_level', 1)->firstOrFail();
        $group = Group::factory()->for($year)->for($grade)->create();
        $assignment = TeachingAssignment::factory()->for($group)->create();
        YearSubject::factory()->create(['academic_year_id' => $year->id, 'grade_id' => $grade->id, 'subject_id' => $assignment->subject_id, 'weekly_hours' => 1]);
        $this->actingAs($admin);
        $shift = $this->configure($year, 'shift', ['name' => 'Mañana', 'days' => range(1, 7), 'starts' => '07:00', 'ends' => '13:00'], 'school_shifts');
        $block = $this->configure($year, 'block', ['school_shift_id' => $shift, 'name' => 'Primero', 'starts' => '08:00', 'ends' => '09:00', 'is_break' => 0], 'school_blocks');
        $room = $this->configure($year, 'room', ['name' => 'Aula 1'], 'school_rooms');
        $version = $this->version($year);

        return [$admin, $year, $group, $assignment, $shift, $block, $room, $version];
    }

    private function configure(AcademicYear $year, string $type, array $data, string $table): int
    {
        $this->post(route('timetable.configure', [$year, $type]), $data)->assertSessionHasNoErrors();

        return DB::table($table)->max('id');
    }

    private function version(AcademicYear $year, array $data = []): int
    {
        $this->post(route('timetable.create', $year), $data + ['name' => 'Horario escolar', 'starts_on' => today()->toDateString(), 'ends_on' => today()->addDays(30)->toDateString(), 'hour_minutes' => 60])->assertSessionHasNoErrors();

        return DB::table('timetable_versions')->max('id');
    }

    private function entry(AcademicYear $year, int $version, TeachingAssignment $a, int $block, int $room, array $data = [])
    {
        return $this->post(route('timetable.entry', [$year, $version]), $data + ['assignment_id' => $a->id, 'school_block_id' => $block, 'school_room_id' => $room, 'weekday' => today()->isoWeekday()]);
    }

    public function test_conflicts_use_actual_intervals_for_group_teacher_and_room(): void
    {
        [, $year, $group, $a, , $block, $room, $version] = $this->setupTimetable();
        $otherShift = $this->configure($year, 'shift', ['name' => 'Otra jornada', 'days' => range(1, 7), 'starts' => '08:00', 'ends' => '14:00'], 'school_shifts');
        $overlap = $this->configure($year, 'block', ['school_shift_id' => $otherShift, 'name' => 'Cruce', 'starts' => '08:30', 'ends' => '09:30', 'is_break' => 0], 'school_blocks');
        $anotherRoom = $this->configure($year, 'room', ['name' => 'Aula 2'], 'school_rooms');
        $second = Group::factory()->for($year)->for($group->grade)->create(['code' => '102']);
        $sameTeacher = TeachingAssignment::factory()->for($second)->for($a->teacher)->for($a->subject)->create();
        $sameGroup = TeachingAssignment::factory()->for($group)->create();
        YearSubject::factory()->create(['academic_year_id' => $year->id, 'grade_id' => $group->grade_id, 'subject_id' => $sameGroup->subject_id, 'weekly_hours' => 1]);
        $this->entry($year, $version, $a, $block, $room)->assertSessionHasNoErrors();
        $this->entry($year, $version, $sameGroup, $overlap, $anotherRoom)->assertSessionHasErrors(['schedule' => 'El grupo ya tiene una clase en ese intervalo.']);
        $this->entry($year, $version, $sameTeacher, $overlap, $anotherRoom)->assertSessionHasErrors(['schedule' => 'El docente ya tiene una clase en ese intervalo.']);
        $different = TeachingAssignment::factory()->for($second)->for($sameGroup->subject)->create();
        $this->entry($year, $version, $different, $overlap, $room)->assertSessionHasErrors(['schedule' => 'El aula ya está ocupada en ese intervalo.']);
        $this->assertDatabaseCount('timetable_entries', 1);
    }

    public function test_editing_checks_availability_break_and_weekly_intensity(): void
    {
        [, $year, , $a, $shift, $block, $room, $version] = $this->setupTimetable();
        $day = today()->isoWeekday();
        $break = $this->configure($year, 'block', ['school_shift_id' => $shift, 'name' => 'Recreo', 'starts' => '09:00', 'ends' => '09:30', 'is_break' => 1], 'school_blocks');
        $this->entry($year, $version, $a, $break, $room)->assertSessionHasErrors('schedule');
        $this->configure($year, 'availability', ['teacher_id' => $a->teacher_id, 'weekday' => $day, 'starts' => '08:15', 'ends' => '08:45', 'available' => 0], 'school_availability');
        $this->entry($year, $version, $a, $block, $room)->assertSessionHasErrors(['schedule' => 'El docente tiene una restricción de disponibilidad.']);
        $this->delete(route('timetable.availability.delete', [$year, DB::table('school_availability')->max('id')]))->assertSessionHasNoErrors();
        $this->entry($year, $version, $a, $block, $room)->assertSessionHasNoErrors();
        $newDay = $day % 7 + 1;
        $this->entry($year, $version, $a, $block, $room, ['weekday' => $newDay])->assertSessionHasErrors(['schedule' => 'La clase supera la intensidad semanal del plan.']);
        $id = DB::table('timetable_entries')->value('id');
        $this->entry($year, $version, $a, $block, $room, ['weekday' => $newDay, 'entry_id' => $id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('timetable_entries', ['id' => $id, 'weekday' => $newDay]);
        $this->get(route('timetable.configuration', $year))->assertOk()->assertSee('Recreo');
        $this->get(route('timetable.show', [$year, $version]))->assertOk()->assertSee('Editar clase');
    }

    public function test_publication_is_explicit_immutable_and_preserves_versions_and_pdf(): void
    {
        [$admin,$year,$group,$a,,$block,$room,$v1] = $this->setupTimetable();
        $teacher = $a->teacher->user;
        $this->actingAs($teacher)->get(route('timetable.show', [$year, $v1]))->assertForbidden();
        $this->post(route('timetable.publish', [$year, $v1]), ['confirm' => 1])->assertForbidden();
        $this->actingAs($admin)->post(route('timetable.publish', [$year, $v1]), ['confirm' => 1])->assertSessionHasErrors('schedule');
        $this->entry($year, $v1, $a, $block, $room)->assertSessionHasNoErrors();
        $this->post(route('timetable.publish', [$year, $v1]), ['confirm' => 1])->assertSessionHasNoErrors();
        $this->entry($year, $v1, $a, $block, $room)->assertForbidden();
        $this->actingAs($teacher)->get(route('timetable.pdf', [$year, $v1, 'group' => $group->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($admin);
        $next = today()->addDays(10);
        $v2 = $this->version($year, ['name' => 'Revisión', 'copy' => $v1, 'starts_on' => $next->toDateString()]);
        $this->post(route('timetable.publish', [$year, $v2]), ['confirm' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('timetable_versions', ['id' => $v1, 'state' => 'archived', 'ends_override' => $next->copy()->subDay()->toDateString()]);
        $this->assertDatabaseHas('timetable_versions', ['id' => $v2, 'state' => 'published']);
        $this->assertDatabaseCount('timetable_entries', 2);
    }

    public function test_substitute_can_record_linked_attendance_and_cancellation_cannot_rewrite_it(): void
    {
        [$admin,$year,$group,$a,,$block,$room,$version] = $this->setupTimetable();
        $this->entry($year, $version, $a, $block, $room)->assertSessionHasNoErrors();
        $this->post(route('timetable.publish', [$year, $version]), ['confirm' => 1])->assertSessionHasNoErrors();
        $entry = DB::table('timetable_entries')->value('id');
        $date = today()->toDateString();
        $url = route('timetable.exception', [$year, $version, $entry]);
        $substitute = Teacher::factory()->create();
        $this->post($url, ['day' => $date, 'operation' => 'cancel', 'reason' => 'Jornada especial'])->assertSessionHasNoErrors();
        $period = Period::factory()->for($year)->create(['is_active' => true]);
        DB::table('attendance_period_rules')->insert(['period_id' => $period->id, 'starts_on' => $date, 'ends_on' => $date, 'daily_enabled' => 0, 'class_enabled' => 1, 'source' => 'class', 'absence_states' => '["absent"]']);
        $student = Enrollment::factory()->for($group)->create();
        $start = route('attendance.start', $group);
        $payload = ['period_id' => $period->id, 'day' => $date, 'timetable_entry_id' => $entry];
        $this->post($start, $payload)->assertUnprocessable();
        $this->post($url, ['day' => $date, 'operation' => 'substitute', 'teacher_id' => $substitute->id, 'reason' => 'Docente ausente'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('teacher_subject_group', ['id' => $a->id, 'teacher_id' => $a->teacher_id]);
        $this->actingAs($a->teacher->user)->post($start, $payload)->assertForbidden();
        $this->actingAs($substitute->user)->get(route('attendance.group', [$group, 'day' => $date]))->assertOk()->assertSee('Sustitución');
        $this->post($start, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $session = DB::table('attendance_sessions')->where('timetable_entry_id', $entry)->sole();
        $this->putJson(route('attendance.save', [$group, $session->id]), ['rows' => [$student->id => ['status' => 'present', 'revision' => 0]]])->assertOk();
        $this->assertSame($substitute->user_id, $session->responsible_user_id);
        $this->actingAs($admin)->post($url, ['day' => $date, 'operation' => 'cancel', 'reason' => 'Modificar incidencia'])->assertSessionHasErrors('schedule');
    }

    public function test_generator_can_produce_partial_draft_without_publishing(): void
    {
        [, $year,$group,$a,$shift,,, $version] = $this->setupTimetable();
        YearSubject::where('academic_year_id', $year->id)->where('subject_id', $a->subject_id)->update(['weekly_hours' => 8]);
        $this->post(route('timetable.generate',[$year, $version]),['shift' => $shift, 'group' => $group->id])->assertSessionHasNoErrors();
        $this->assertSame(7,DB::table('timetable_entries')->where('timetable_version_id',$version)->count());
        $this->assertDatabaseHas('timetable_versions',['id' => $version, 'state' => 'draft', 'published_at' => null]);
        $this->get(route('timetable.show',[$year, $version]))->assertOk()->assertSee('60 min');
    }
}
