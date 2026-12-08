<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\Period;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Period> */
class PeriodFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_year_id' => AcademicYear::factory(),
            'name' => 'Período 1', 'number' => 1, 'weight' => 25, 'is_active' => false,
        ];
    }
}
