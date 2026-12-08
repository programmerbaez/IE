<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Group;
use App\Models\Period;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Models\YearSubject;

class AcademicCatalog
{
    public const SECTIONS = [
        'years' => ['Años lectivos', AcademicYear::class, [
            'year' => ['Año', 'required|integer|between:2000,2200'],
            'is_current' => ['Año vigente', 'required|boolean', 'boolean'],
            'editing_enabled' => ['Edición habilitada', 'sometimes|boolean', 'boolean'],
        ]],
        'periods' => ['Períodos', Period::class, [
            'academic_year_id' => ['Año lectivo', 'required|exists:academic_years,id', AcademicYear::class, 'year'],
            'name' => ['Nombre', 'required|string|max:80'],
            'number' => ['Número', 'required|integer|between:1,4'],
            'weight' => ['Peso (%)', 'required|integer|between:1,100'],
            'is_active' => ['Abierto para edición', 'required|boolean', 'boolean'],
        ]],
        'grades' => ['Grados', Grade::class, [
            'name' => ['Nombre', 'required|string|max:80'],
            'numeric_level' => ['Nivel', 'required|integer|between:1,11'],
        ]],
        'groups' => ['Grupos y directores', Group::class, [
            'academic_year_id' => ['Año lectivo', 'required|exists:academic_years,id', AcademicYear::class, 'year'],
            'grade_id' => ['Grado', 'required|exists:grades,id', Grade::class, 'name'],
            'code' => ['Código', 'required|regex:/^[1-9][0-9]{2,3}$/'],
            'director_teacher_id' => ['Director de curso', 'nullable|exists:teachers,id', Teacher::class, 'display_name'],
        ]],
        'subjects' => ['Materias', Subject::class, [
            'name' => ['Materia', 'required|string|max:120'],
            'code' => ['Código', 'required|string|max:15'],
            'area_name' => ['Área', 'required|string|max:100'],
        ]],
        'curriculum' => ['Plan de estudios', YearSubject::class, [
            'academic_year_id' => ['Año lectivo', 'required|exists:academic_years,id', AcademicYear::class, 'year'],
            'grade_id' => ['Grado', 'required|exists:grades,id', Grade::class, 'name'],
            'subject_id' => ['Materia', 'required|exists:subjects,id', Subject::class, 'name'],
            'subject_name' => ['Nombre en boletines', 'nullable|string|max:120'],
            'area_name' => ['Área en este año', 'nullable|string|max:100'],
            'weekly_hours' => ['Horas semanales', 'required|integer|between:1,40'],
        ]],
        'teachers' => ['Profesores', User::class, [
            'name' => ['Nombre', 'required|string|max:120'],
            'email' => ['Correo', 'required|email|max:150', 'email'],
            'document_number' => ['Documento', 'nullable|string|max:25'],
            'phone' => ['Teléfono', 'nullable|string|max:35'],
            'specialty' => ['Especialidad', 'required|string|max:120'],
            'title' => ['Título', 'required|string|max:120'],
            'password' => ['Contraseña inicial o nueva', 'nullable|string|min:12|max:72', 'password'],
            'is_active' => ['Cuenta activa', 'required|boolean', 'boolean'],
        ]],
        'assignments' => ['Carga académica', TeachingAssignment::class, [
            'group_id' => ['Grupo', 'required|exists:groups,id', Group::class, 'display_name'],
            'subject_id' => ['Materia', 'required|exists:subjects,id', Subject::class, 'name'],
            'teacher_id' => ['Profesor', 'required|exists:teachers,id', Teacher::class, 'display_name'],
        ]],
        'students' => ['Estudiantes', Student::class, [
            'document_type' => ['Tipo de documento', 'required|in:RC,TI,CC,CE,PEP,PPT,PA', ['RC', 'TI', 'CC', 'CE', 'PEP', 'PPT', 'PA']],
            'document_number' => ['Documento', 'required|string|max:25'],
            'first_name' => ['Nombres', 'required|string|max:90'],
            'last_name' => ['Apellidos', 'required|string|max:90'],
            'birth_date' => ['Nacimiento', 'required|date|before:today', 'date'],
            'guardian_name' => ['Acudiente', 'required|string|max:120'],
            'guardian_phone' => ['Teléfono del acudiente', 'required|string|max:35'],
            'status' => ['Estado', 'required|in:active,retired', ['active' => 'Activo', 'retired' => 'Retirado']],
        ]],
        'enrollments' => ['Matrículas', Enrollment::class, [
            'student_id' => ['Estudiante', 'required|exists:students,id', Student::class, 'display_name'],
            'group_id' => ['Grupo', 'required|exists:groups,id', Group::class, 'display_name'],
            'status' => ['Estado', 'required|in:active,retired', ['active' => 'Activa', 'retired' => 'Retirada']],
        ]],
    ];
}
