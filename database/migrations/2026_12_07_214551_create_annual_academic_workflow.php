<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_years', function (Blueprint $table) {
            $table->boolean('editing_enabled')->default(true);
            $table->timestamp('finalized_at')->nullable();
        });
        DB::table('academic_years')->where('is_current', false)->update(['editing_enabled' => false]);
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_reopen_academic_year')->default(false);
        });
        Schema::create('year_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->foreignId('grade_id')->constrained();
            $table->foreignId('subject_id')->constrained();
            $table->string('grade_name');
            $table->unsignedTinyInteger('grade_level');
            $table->string('subject_name');
            $table->string('area_name');
            $table->unsignedTinyInteger('weekly_hours')->nullable();
            $table->timestamps();
            $table->unique(['academic_year_id', 'grade_id', 'subject_id']);
        });
        DB::statement(<<<'SQL'
            WITH historical_plan AS (
                SELECT years.id AS year_id, curriculum.grade_id, curriculum.subject_id, curriculum.weekly_hours AS hours
                FROM academic_years AS years CROSS JOIN grade_subject AS curriculum
                UNION
                SELECT groups.academic_year_id, groups.grade_id, assignments.subject_id, NULL
                FROM teacher_subject_group AS assignments JOIN groups ON groups.id = assignments.group_id
                UNION
                SELECT enrollment.academic_year_id, groups.grade_id, scores.subject_id, NULL
                FROM scores JOIN enrollments AS enrollment ON enrollment.id = scores.enrollment_id
                JOIN groups ON groups.id = enrollment.group_id
            )
            INSERT INTO year_subjects (academic_year_id, grade_id, subject_id, grade_name, grade_level, subject_name, area_name, weekly_hours, created_at, updated_at)
            SELECT plan.year_id, plan.grade_id, plan.subject_id, grades.name, grades.numeric_level, subjects.name, subjects.area_name, MAX(plan.hours), CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM historical_plan AS plan JOIN grades ON grades.id = plan.grade_id JOIN subjects ON subjects.id = plan.subject_id
            GROUP BY plan.year_id, plan.grade_id, plan.subject_id
            SQL);

        Schema::create('annual_policies', function (Blueprint $table) {
            $table->foreignId('academic_year_id')->primary()->constrained();
            $table->json('settings');
        });
        Schema::create('academic_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained();
            $table->foreignId('year_subject_id')->constrained();
            $table->unsignedBigInteger('teacher_id');
            $table->string('teacher_name');
            $table->decimal('original_score', 5, 3);
            $table->decimal('recovery_score', 3, 2);
            $table->date('performed_on');
            $table->text('observation');
            $table->boolean('passed');
            $table->string('basis', 64);
            $table->timestamp('created_at');
            $table->index(['enrollment_id', 'year_subject_id', 'id']);
        });
        Schema::create('promotion_decisions', function (Blueprint $table) {
            $table->foreignId('enrollment_id')->primary()->constrained();
            $table->string('outcome');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('decided_by');
            $table->timestamp('decided_at');
            $table->string('basis', 64);
        });
        Schema::create('year_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->unsignedBigInteger('closed_by');
            $table->timestamp('closed_at');
            $table->timestamp('reopened_at')->nullable();
            $table->unsignedBigInteger('reopened_by')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->json('settings');
            $table->json('periods');
            $table->index(['academic_year_id', 'id']);
        });
        Schema::create('annual_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('year_closure_id')->constrained();
            $table->foreignId('enrollment_id')->constrained();
            $table->string('outcome');
            $table->json('snapshot');
            $table->unique(['year_closure_id', 'enrollment_id']);
            $table->index('enrollment_id');
        });
        Schema::create('promotion_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('annual_result_id')->constrained();
            $table->foreignId('enrollment_id')->unique()->constrained();
            $table->timestamp('created_at');
        });

        foreach (['annual_results', 'academic_recoveries', 'promotion_transfers'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER protect_{$table}_{$operation} BEFORE {$operation} ON {$table}
                    BEGIN
                        SELECT RAISE(ABORT, 'Academic history is append-only');
                    END
                    SQL);
            }
        }
    }

    public function down(): void
    {
        foreach (['promotion_transfers', 'annual_results', 'year_closures', 'promotion_decisions', 'academic_recoveries', 'annual_policies', 'year_subjects'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('can_reopen_academic_year'));
        Schema::table('academic_years', fn (Blueprint $table) => $table->dropColumn(['editing_enabled', 'finalized_at']));
    }
};
