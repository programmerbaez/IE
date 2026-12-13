<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\DirectorObservation;
use App\Models\Score;
use App\Models\Student;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AcademicDemoSeeder extends Seeder
{
    private const DEMO_YEAR = 2025;

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        DB::transaction(function (): void {
            if (AcademicYear::where('year', self::DEMO_YEAR)->exists()) {
                $this->command?->warn('El año '.self::DEMO_YEAR.' ya existe. No se modificaron datos.');

                return;
            }

            $source = AcademicYear::with(['curriculum', 'groups.assignments'])->where('is_current', true)->sole();
            if ($source->groups->isEmpty()) {
                throw new RuntimeException('El año vigente no tiene grupos para la demostración.');
            }

            $year = AcademicYear::create(['year' => self::DEMO_YEAR, 'is_current' => false]);
            $periods = collect(range(1, 4))->map(fn (int $number) => $year->periods()->create([
                'name' => "Período {$number}", 'number' => $number, 'weight' => 25, 'is_active' => $number === 4,
            ]));
            foreach ($source->curriculum as $subject) {
                $year->curriculum()->save($subject->replicate());
            }

            $faker = fake('es_ES');
            $faker->seed(self::DEMO_YEAR);
            foreach ($source->groups as $original) {
                $subjects = $source->curriculum->where('grade_id', $original->grade_id);
                if ($subjects->isEmpty() || $subjects->pluck('subject_id')->diff($original->assignments->pluck('subject_id'))->isNotEmpty()) {
                    throw new RuntimeException("Plan de estudios o asignaciones incompletas en el grupo {$original->code}.");
                }

                $group = $year->groups()->save($original->replicate());
                foreach ($original->assignments as $assignment) {
                    $group->assignments()->save($assignment->replicate()->fill(['academic_year_id' => $year->id]));
                }

                foreach (range(1, 8) as $number) {
                    $student = Student::create([
                        'document_type' => 'TI', 'document_number' => sprintf('%d%04d%02d', self::DEMO_YEAR, $group->id, $number),
                        'first_name' => $faker->firstName(), 'last_name' => $faker->lastName(),
                        'birth_date' => now()->setDate(self::DEMO_YEAR, 1, 1)->subYears($subjects->first()->grade_level + 5)->subDays($number * 17)->toDateString(),
                        'guardian_name' => $faker->name(), 'guardian_phone' => sprintf('300%05d%02d', $group->id, $number),
                    ]);
                    DB::table('guardians')->insert([
                        'legacy_student_id' => $student->id, 'first_name' => $student->guardian_name, 'phone' => $student->guardian_phone,
                    ]);
                    $enrollment = $group->enrollments()->create(['student_id' => $student->id, 'academic_year_id' => $year->id]);
                    foreach ($periods as $period) {
                        foreach ($subjects as $subject) {
                            $score = $faker->numberBetween(24, 50) / 10;
                            Score::create([
                                'enrollment_id' => $enrollment->id, 'subject_id' => $subject->subject_id, 'period_id' => $period->id,
                                'numeric_score' => $score, 'absences' => $faker->numberBetween(0, 3),
                                'observation' => $score < 3 ? 'Requiere reforzar los contenidos del período.' : null,
                            ]);
                        }
                        DirectorObservation::create([
                            'enrollment_id' => $enrollment->id, 'period_id' => $period->id,
                            'behavior_score' => $faker->numberBetween(36, 50) / 10,
                            'general_observation' => 'Participa en las actividades y cumple sus compromisos de grupo.',
                        ]);
                    }
                }
            }
        });
    }
}
