<?php

namespace Database\Factories;

use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Student> */
class StudentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'document_type' => 'TI',
            'document_number' => fake()->unique()->numerify('100#######'),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'birth_date' => now()->subYears(fake()->numberBetween(6, 16))->toDateString(),
            'guardian_name' => fake()->name(),
            'guardian_phone' => fake()->numerify('3#########'),
            'status' => 'active',
        ];
    }
}
