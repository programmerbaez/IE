<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\DirectorObservation;
use App\Models\Grade;
use App\Models\Group;
use App\Models\Score;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        DB::transaction(function () {
            $password = Hash::make('Demo-ie-2026!');
            User::forceCreate(['name' => 'Coordinación Académica', 'email' => 'admin@ie.test', 'password' => $password, 'role' => 'admin']);
            $teachers = collect([
                ['Juan Rivera', 'juan', 'Matemáticas'],
                ['Laura Mendoza', 'laura', 'Humanidades'],
                ['Camila Rojas', 'camila', 'Ciencias'],
                ['Diego Torres', 'diego', 'Educación física'],
            ])->map(function ($info, $index) use ($password) {
                [$name, $username, $specialty] = $info;
                $user = User::forceCreate(['name' => $name, 'email' => $username.'@ie.test', 'password' => $password, 'document_number' => '90000'.$index, 'role' => 'teacher']);

                return Teacher::create(['user_id' => $user->id, 'specialty' => $specialty, 'title' => 'Licenciado/a']);
            });

            $year = AcademicYear::create(['year' => now()->year, 'is_current' => true]);
            $periods = collect(range(1, 4))->map(fn ($number) => $year->periods()->create([
                'name' => "Período {$number}", 'number' => $number, 'weight' => 25, 'is_active' => $number === 2,
            ]));
            $subjects = collect([
                ['Matemáticas', 'MAT', 'Matemáticas', 5, 0],
                ['Lengua castellana', 'LEN', 'Humanidades', 5, 1],
                ['Ciencias naturales', 'CNA', 'Ciencias', 4, 2],
                ['Ciencias sociales', 'SOC', 'Sociales', 3, 1],
                ['Inglés', 'ING', 'Humanidades', 3, 1],
                ['Educación física', 'EFI', 'Educación física', 2, 3],
            ])->map(fn ($item) => [Subject::create(['name' => $item[0], 'code' => $item[1], 'area_name' => $item[2]]), $item[3], $teachers[$item[4]]->id]);

            $faker = fake('es_ES');
            $faker->seed(306);
            foreach (['Primero', 'Segundo', 'Tercero', 'Cuarto', 'Quinto', 'Sexto', 'Séptimo', 'Octavo', 'Noveno', 'Décimo', 'Undécimo'] as $index => $name) {
                $level = $index + 1;
                $grade = Grade::create(['name' => $name, 'numeric_level' => $level]);
                foreach ($subjects as [$subject, $hours]) {
                    $grade->subjects()->attach($subject, ['weekly_hours' => $hours]);
                    $year->curriculum()->create([
                        'grade_id' => $grade->id, 'subject_id' => $subject->id, 'grade_name' => $grade->name,
                        'grade_level' => $grade->numeric_level, 'subject_name' => $subject->name,
                        'area_name' => $subject->area_name, 'weekly_hours' => $hours,
                    ]);
                }
                foreach ($level < 11 ? [1, 2] : [1] as $section) {
                    $director = $level === 10 ? $teachers[0] : $teachers[($level + $section) % 3];
                    $group = Group::create(['grade_id' => $grade->id, 'academic_year_id' => $year->id, 'code' => (string) ($level * 100 + $section), 'director_teacher_id' => $director->id]);
                    foreach ($subjects as [$subject, , $teacherId]) {
                        TeachingAssignment::create(['group_id' => $group->id, 'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'teacher_id' => $teacherId]);
                    }
                    foreach (range(1, 8) as $number) {
                        $student = Student::create([
                            'document_type' => 'TI', 'document_number' => '100'.$group->code.str_pad($number, 2, '0', STR_PAD_LEFT),
                            'first_name' => $faker->firstName(), 'last_name' => $faker->lastName(),
                            'birth_date' => now()->subYears($level + 5)->subDays($number * 17)->toDateString(),
                            'guardian_name' => $faker->name(), 'guardian_phone' => '300000'.str_pad($number, 4, '0', STR_PAD_LEFT),
                        ]);
                        $enrollment = $group->enrollments()->create(['student_id' => $student->id, 'academic_year_id' => $year->id]);
                        foreach ($periods->take(2) as $period) {
                            foreach ($subjects as [$subject]) {
                                $score = $faker->numberBetween(24, 50) / 10;
                                Score::create(['enrollment_id' => $enrollment->id, 'subject_id' => $subject->id, 'period_id' => $period->id, 'numeric_score' => $score, 'absences' => $faker->numberBetween(0, 3), 'observation' => $score < 3 ? 'Requiere reforzar los contenidos del período.' : null]);
                            }
                            DirectorObservation::create(['enrollment_id' => $enrollment->id, 'period_id' => $period->id, 'behavior_score' => $faker->numberBetween(36, 50) / 10, 'general_observation' => 'Participa en las actividades y cumple sus compromisos de grupo.']);
                        }
                    }
                }
            }
        });
    }
}
