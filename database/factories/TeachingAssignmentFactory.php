<?php

namespace Database\Factories;

use App\Models\Group;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TeachingAssignment> */
class TeachingAssignmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'teacher_id' => Teacher::factory(),
            'group_id' => Group::factory(),
            'subject_id' => function (array $attributes) {
                $grade = Group::findOrFail($attributes['group_id'])->grade;
                $subject = Subject::factory()->create();
                $grade->subjects()->attach($subject, ['weekly_hours' => 3]);

                return $subject->id;
            },
            'academic_year_id' => fn (array $attributes) => Group::findOrFail($attributes['group_id'])->academic_year_id,
        ];
    }
}
