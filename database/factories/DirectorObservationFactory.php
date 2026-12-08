<?php

namespace Database\Factories;

use App\Models\DirectorObservation;
use App\Models\Enrollment;
use App\Models\Period;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DirectorObservation> */
class DirectorObservationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'period_id' => fn (array $attributes) => Period::firstOrCreate(
                ['academic_year_id' => Enrollment::findOrFail($attributes['enrollment_id'])->academic_year_id, 'number' => 1],
                ['name' => 'Período 1', 'weight' => 25],
            )->id,
            'behavior_score' => fake()->numberBetween(35, 50) / 10,
            'general_observation' => 'Participa con respeto en las actividades del curso.',
        ];
    }
}
