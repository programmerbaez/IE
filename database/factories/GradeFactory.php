<?php

namespace Database\Factories;

use App\Models\Grade;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Grade> */
class GradeFactory extends Factory
{
    public function definition(): array
    {
        $level = fake()->unique()->numberBetween(1, 11);

        return ['name' => 'Grado '.$level, 'numeric_level' => $level];
    }
}
