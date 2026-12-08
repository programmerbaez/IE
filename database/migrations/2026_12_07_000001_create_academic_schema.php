<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('document_number')->nullable()->unique();
            $table->string('phone')->nullable();
            $table->string('role')->default('teacher');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('teachers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->string('specialty');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('academic_years', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->boolean('is_current')->default(false);
            $table->timestamps();
        });

        Schema::create('periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->string('name');
            $table->unsignedTinyInteger('number');
            $table->unsignedTinyInteger('weight');
            $table->boolean('is_active')->default(false);
            $table->unique(['academic_year_id', 'number']);
            $table->timestamps();
        });

        Schema::create('grades', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedTinyInteger('numeric_level')->unique();
            $table->timestamps();
        });

        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_id')->constrained();
            $table->foreignId('academic_year_id')->constrained();
            $table->string('code');
            $table->foreignId('director_teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->unique(['academic_year_id', 'code']);
            $table->timestamps();
        });

        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('area_name');
            $table->timestamps();
        });

        Schema::create('grade_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_id')->constrained();
            $table->foreignId('subject_id')->constrained();
            $table->unsignedTinyInteger('weekly_hours');
            $table->unique(['grade_id', 'subject_id']);
            $table->timestamps();
        });

        Schema::create('teacher_subject_group', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained();
            $table->foreignId('subject_id')->constrained();
            $table->foreignId('group_id')->constrained();
            $table->foreignId('academic_year_id')->constrained();
            $table->unique(['group_id', 'subject_id']);
            $table->index(['teacher_id', 'academic_year_id']);
            $table->timestamps();
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->string('document_type');
            $table->string('document_number')->unique();
            $table->string('first_name');
            $table->string('last_name');
            $table->date('birth_date');
            $table->string('guardian_name');
            $table->string('guardian_phone');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained();
            $table->foreignId('group_id')->constrained();
            $table->foreignId('academic_year_id')->constrained();
            $table->string('status')->default('active');
            $table->unique(['student_id', 'academic_year_id']);
            $table->index(['group_id', 'status']);
            $table->timestamps();
        });

        Schema::create('scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained();
            $table->foreignId('subject_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->decimal('numeric_score', 3, 1);
            $table->unsignedSmallInteger('absences')->default(0);
            $table->text('observation')->nullable();
            $table->unique(['enrollment_id', 'subject_id', 'period_id']);
            $table->index(['period_id', 'subject_id']);
            $table->timestamps();
        });

        Schema::create('director_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->decimal('behavior_score', 3, 1);
            $table->text('general_observation')->nullable();
            $table->unique(['enrollment_id', 'period_id']);
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX one_current_year ON academic_years (is_current) WHERE is_current = 1');
        DB::statement('CREATE UNIQUE INDEX one_active_period ON periods (academic_year_id) WHERE is_active = 1');
    }

    public function down(): void
    {
        Schema::dropIfExists('director_observations');
        Schema::dropIfExists('scores');
        Schema::dropIfExists('enrollments');
        Schema::dropIfExists('students');
        Schema::dropIfExists('teacher_subject_group');
        Schema::dropIfExists('grade_subject');
        Schema::dropIfExists('subjects');
        Schema::dropIfExists('groups');
        Schema::dropIfExists('grades');
        Schema::dropIfExists('periods');
        Schema::dropIfExists('academic_years');
        Schema::dropIfExists('teachers');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['document_number']);
            $table->dropColumn(['document_number', 'phone', 'role', 'is_active']);
        });
    }
};
