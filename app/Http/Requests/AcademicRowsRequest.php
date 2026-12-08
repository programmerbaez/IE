<?php

namespace App\Http\Requests;

use App\Services\AttendanceRegister;
use Illuminate\Foundation\Http\FormRequest;

class AcademicRowsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $teacherId = $user->teacher?->id;
        if ($this->routeIs('direction.update')) {
            return $user->role === 'admin' || ($teacherId !== null && $this->route('group')->director_teacher_id === $teacherId);
        }

        return $teacherId !== null && $this->route('assignment')->teacher_id === $teacherId;
    }

    public function rules(): array
    {
        $director = $this->routeIs('direction.update');
        $manual = $director || (app(AttendanceRegister::class)->rule($this->route('period')->id)?->source ?? 'manual') === 'manual';
        $score = ['required', 'numeric', 'between:1,5', 'regex:/^[1-5](?:\.[0-9])?$/D'];
        $text = ['nullable', 'string', 'max:2000'];

        return [
            'rows' => ['required', 'array', 'min:1'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'rows.*' => $director ? 'array:behavior_score,general_observation,revision' : 'array:numeric_score,absences,observation,revision',
            'rows.*.revision' => ['required', 'integer', 'min:0'],
            ...($director ? [
                'rows.*.behavior_score' => $score,
                'rows.*.general_observation' => $text,
            ] : [
                'rows.*.numeric_score' => $score,
                'rows.*.absences' => [$manual ? 'required' : 'nullable', 'integer', 'between:0,999'],
                'rows.*.observation' => $text,
            ]),
        ];
    }

    public function messages(): array
    {
        return [
            'rows.*.numeric_score.*' => 'Ingresa una nota de 1.0 a 5.0 con máximo un decimal.',
            'rows.*.behavior_score.*' => 'Ingresa una valoración de 1.0 a 5.0 con máximo un decimal.',
            'rows.*.absences.*' => 'Las fallas deben ser un entero entre 0 y 999.',
        ];
    }
}
