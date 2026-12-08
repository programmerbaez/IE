<?php

namespace Database\Factories;

use App\Models\Grade;
use App\Models\GradeSubject;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GradeSubject> */
class GradeSubjectFactory extends Factory
{
    public function definition(): array
    {
        return ['grade_id' => Grade::factory(), 'subject_id' => Subject::factory(), 'weekly_hours' => fake()->numberBetween(1, 5)];
    }
}
