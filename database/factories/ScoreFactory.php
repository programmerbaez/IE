<?php

namespace Database\Factories;

use App\Models\Enrollment;
use App\Models\Period;
use App\Models\Score;
use App\Models\TeachingAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Score> */
class ScoreFactory extends Factory
{
    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'subject_id' => fn (array $attributes) => TeachingAssignment::factory()
                ->for(Enrollment::findOrFail($attributes['enrollment_id'])->group)
                ->create()->subject_id,
            'period_id' => fn (array $attributes) => Period::firstOrCreate(
                ['academic_year_id' => Enrollment::findOrFail($attributes['enrollment_id'])->academic_year_id, 'number' => 1],
                ['name' => 'Período 1', 'weight' => 25],
            )->id,
            'numeric_score' => fake()->numberBetween(10, 50) / 10,
            'absences' => fake()->numberBetween(0, 3),
        ];
    }
}
