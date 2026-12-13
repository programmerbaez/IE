<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditEntry extends Model
{
    public $timestamps = false;

    public const ENTITIES = [
        'backups' => 'Copias de seguridad',
        'scores' => 'Calificaciones',
        'director_observations' => 'Convivencia',
        'periods' => 'Períodos',
        'academic_years' => 'Años lectivos',
        'enrollments' => 'Matrículas',
        'teacher_subject_group' => 'Carga académica',
        'grade_subject' => 'Plan de estudios',
        'groups' => 'Grupos y dirección',
        'users' => 'Cuentas',
        'teachers' => 'Profesores',
        'grades' => 'Grados',
        'subjects' => 'Materias',
        'students' => 'Estudiantes',
        'guardians' => 'Perfiles de acudientes',
        'guardian_authorizations' => 'Autorizaciones de acudientes',
        'portal_accounts' => 'Cuentas del portal',
        'portal_publications' => 'Publicaciones académicas',
        'portal_announcements' => 'Comunicados del portal',
        'academic_followups' => 'Seguimiento académico',
        'academic_alert_settings' => 'Reglas de seguimiento',
        'school_shifts' => 'Jornadas',
        'school_blocks' => 'Bloques horarios',
        'school_rooms' => 'Aulas',
        'school_availability' => 'Disponibilidad docente',
        'timetable_versions' => 'Versiones de horario',
        'timetable_entries' => 'Clases programadas',
        'timetable_exceptions' => 'Excepciones de horario',
        'attendance_sessions' => 'Planillas de asistencia',
        'attendance_period_rules' => 'Criterios de asistencia',
        'attendance_non_school_days' => 'Días no lectivos',
        'attendance_justifications' => 'Justificaciones de asistencia',
        'attendance_adjustments' => 'Ajustes de fallas',
        'year_subjects' => 'Planes por año',
        'annual_policies' => 'Criterios anuales',
        'academic_recoveries' => 'Recuperaciones',
        'promotion_decisions' => 'Decisiones anuales',
        'year_closures' => 'Cierres anuales',
        'promotion_transfers' => 'Matrículas por promoción',
    ];

    public const ACTIONS = [
        'download' => 'Descarga', 'restore' => 'Restauración',
        'publish' => 'Publicación',
        'create' => 'Creación', 'update' => 'Modificación', 'delete' => 'Eliminación',
        'open' => 'Apertura', 'close' => 'Cierre', 'reopen' => 'Reapertura',
        'weight' => 'Ponderación', 'retire' => 'Retiro', 'transfer' => 'Cambio de grupo',
        'reassign' => 'Reasignación', 'activate' => 'Activación', 'deactivate' => 'Desactivación',
        'role' => 'Cambio de rol', 'permission' => 'Cambio de permiso', 'promote' => 'Matrícula de destino',
    ];

    public const FIELD_LABELS = [
        'academic_year_id' => 'Año lectivo (ID)', 'absences' => 'Fallas', 'area_name' => 'Área',
        'behavior_score' => 'Convivencia', 'code' => 'Código', 'director_teacher_id' => 'Director de curso (ID)',
        'enrollment_id' => 'Matrícula (ID)', 'general_observation' => 'Observación general',
        'grade_id' => 'Grado (ID)', 'group_id' => 'Grupo (ID)', 'is_active' => 'Activo',
        'is_current' => 'Vigente', 'name' => 'Nombre', 'number' => 'Número',
        'numeric_level' => 'Nivel', 'numeric_score' => 'Nota', 'observation' => 'Observación',
        'period_id' => 'Período (ID)', 'role' => 'Rol', 'specialty' => 'Especialidad',
        'status' => 'Estado', 'student_id' => 'Estudiante (ID)', 'subject_id' => 'Materia (ID)',
        'teacher_id' => 'Profesor (ID)', 'title' => 'Título', 'user_id' => 'Usuario (ID)',
        'weekly_hours' => 'Horas semanales', 'weight' => 'Peso (%)', 'year' => 'Año',
    ];

    protected function casts(): array
    {
        return [
            'before_values' => 'array',
            'after_values' => 'array',
            'academic_context' => 'array',
        ];
    }
}
