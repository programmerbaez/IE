<?php

namespace App\Http\Requests;

use App\Models\Group;
use App\Services\AcademicCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CatalogRequest extends FormRequest
{
    public function rules(): array
    {
        $section = $this->route('section');
        abort_unless(isset(AcademicCatalog::SECTIONS[$section]), 404);
        $id = $this->route('id');
        [, , $fields] = AcademicCatalog::SECTIONS[$section];
        $rules = array_map(fn ($field) => explode('|', $field[1]), $fields);
        $year = Group::find($this->integer('group_id'))?->academic_year_id;

        $unique = fn ($table, $field) => Rule::unique($table, $field)->ignore($id);
        foreach (match ($section) {
            'years' => ['year' => $unique('academic_years', 'year')],
            'periods' => ['number' => $unique('periods', 'number')->where('academic_year_id', $this->integer('academic_year_id'))],
            'grades' => ['numeric_level' => $unique('grades', 'numeric_level')],
            'groups' => ['code' => $unique('groups', 'code')->where('academic_year_id', $this->integer('academic_year_id'))],
            'subjects' => ['code' => $unique('subjects', 'code')],
            'teachers' => ['email' => $unique('users', 'email'), 'document_number' => $unique('users', 'document_number'), 'password' => $id ? 'nullable' : 'required'],
            'students' => ['document_number' => $unique('students', 'document_number')],
            'curriculum' => ['subject_id' => $unique('year_subjects', 'subject_id')->where('grade_id', $this->integer('grade_id'))->where('academic_year_id', $this->integer('academic_year_id'))],
            'assignments' => ['subject_id' => $unique('teacher_subject_group', 'subject_id')->where('group_id', $this->integer('group_id'))],
            'enrollments' => ['student_id' => $unique('enrollments', 'student_id')->where('academic_year_id', $year)],
        } as $field => $rule) {
            $rules[$field][] = $rule;
        }

        $rules['reason'] = ['nullable', 'string', 'max:1000'];
        $rules['version'] = [$id ? 'required' : 'nullable', 'string', 'size:64'];

        return $rules;
    }

    public function attributes(): array
    {
        return array_map(fn ($field) => mb_strtolower($field[0]), AcademicCatalog::SECTIONS[$this->route('section')][2]);
    }
}
