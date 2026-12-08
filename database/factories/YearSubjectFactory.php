<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\Grade;
use App\Models\Subject;
use App\Models\YearSubject;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<YearSubject> */
class YearSubjectFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_year_id' => AcademicYear::factory(),
            'grade_id' => Grade::factory(),
            'subject_id' => Subject::factory(),
            'grade_name' => fn (array $data): string => Grade::findOrFail($data['grade_id'])->name,
            'grade_level' => fn (array $data): int => Grade::findOrFail($data['grade_id'])->numeric_level,
            'subject_name' => fn (array $data): string => Subject::findOrFail($data['subject_id'])->name,
            'area_name' => fn (array $data): string => Subject::findOrFail($data['subject_id'])->area_name,
            'weekly_hours' => 4,
        ];
    }
}
