<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scores', fn (Blueprint $table) => $table->boolean('manual_absences_recorded')->default(true));
        Schema::create('attendance_period_rules', function (Blueprint $table) {
            $table->foreignId('period_id')->primary()->constrained();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('daily_enabled');
            $table->boolean('class_enabled');
            $table->string('source');
            $table->json('absence_states');
            $table->unsignedSmallInteger('alert_threshold')->nullable();
        });

        Schema::create('attendance_non_school_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained();
            $table->date('day');
            $table->string('label');
            $table->unique(['period_id', 'day']);
        });

        Schema::create('enrollment_group_dates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('group_id')->constrained();
            $table->date('starts_on');
            $table->date('ends_before')->nullable();
            $table->index(['group_id', 'starts_on', 'ends_before']);
        });
        DB::statement('CREATE UNIQUE INDEX enrollment_one_open_group_date ON enrollment_group_dates(enrollment_id) WHERE ends_before IS NULL');

        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained();
            $table->foreignId('group_id')->constrained();
            $table->foreignId('subject_id')->nullable()->constrained();
            $table->date('day');
            $table->unsignedTinyInteger('slot');
            $table->unsignedBigInteger('responsible_user_id');
            $table->string('responsible_name');
            $table->string('subject_name')->nullable();
            $table->index(['period_id', 'group_id', 'day']);
            $table->unique(['group_id', 'day', 'subject_id', 'slot']);
        });
        DB::statement('CREATE UNIQUE INDEX attendance_daily_slot ON attendance_sessions(group_id, day, slot) WHERE subject_id IS NULL');

        Schema::create('attendance_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_session_id')->constrained();
            $table->foreignId('enrollment_id')->constrained();
            $table->string('status')->default('pending');
            $table->text('observation')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->unique(['attendance_session_id', 'enrollment_id']);
            $table->index(['enrollment_id', 'attendance_session_id']);
        });

        Schema::create('attendance_justifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained();
            $table->foreignId('group_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('reason');
            $table->text('observation')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('submitted_by');
            $table->timestamp('submitted_at');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_observation')->nullable();
            $table->string('attachment')->nullable();
            $table->index(['enrollment_id', 'period_id', 'group_id', 'status', 'starts_on', 'ends_on'], 'attendance_justifications_effective');
        });

        Schema::create('attendance_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained();
            $table->foreignId('enrollment_id')->constrained();
            $table->unsignedBigInteger('subject_key');
            $table->integer('delta');
            $table->unique(['enrollment_id', 'period_id', 'subject_key']);
        });

        DB::statement(<<<'SQL'
            INSERT INTO enrollment_group_dates (enrollment_id, group_id, starts_on)
            SELECT id, group_id, date(COALESCE(updated_at, created_at, CURRENT_TIMESTAMP))
            FROM enrollments WHERE status = 'active'
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER enrollment_attendance_start AFTER INSERT ON enrollments
            WHEN NEW.status = 'active'
            BEGIN
                INSERT INTO enrollment_group_dates (enrollment_id, group_id, starts_on)
                VALUES (NEW.id, NEW.group_id, date(COALESCE(NEW.created_at, CURRENT_TIMESTAMP)));
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER enrollment_attendance_guard BEFORE UPDATE OF status, group_id, student_id, academic_year_id ON enrollments
            WHEN (
                EXISTS (
                    SELECT 1 FROM attendance_marks AS mark JOIN attendance_sessions AS session ON session.id = mark.attendance_session_id
                    WHERE mark.enrollment_id = OLD.id AND (
                        OLD.student_id IS NOT NEW.student_id OR OLD.academic_year_id IS NOT NEW.academic_year_id
                        OR ((OLD.group_id IS NOT NEW.group_id OR OLD.status IS NOT NEW.status)
                            AND session.day >= date(COALESCE(NEW.updated_at, CURRENT_TIMESTAMP)))
                    )
                ) OR EXISTS (
                    SELECT 1 FROM attendance_justifications AS proof WHERE proof.enrollment_id = OLD.id AND (
                        OLD.student_id IS NOT NEW.student_id OR OLD.academic_year_id IS NOT NEW.academic_year_id
                        OR ((OLD.group_id IS NOT NEW.group_id OR OLD.status IS NOT NEW.status)
                            AND proof.ends_on >= date(COALESCE(NEW.updated_at, CURRENT_TIMESTAMP)))
                    )
                )
            )
            BEGIN
                SELECT RAISE(ABORT, 'attendance membership conflict');
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER enrollment_attendance_transition AFTER UPDATE OF status, group_id, student_id, academic_year_id ON enrollments
            WHEN OLD.status IS NOT NEW.status OR OLD.group_id IS NOT NEW.group_id
                OR OLD.student_id IS NOT NEW.student_id OR OLD.academic_year_id IS NOT NEW.academic_year_id
            BEGIN
                UPDATE enrollment_group_dates SET ends_before = date(COALESCE(NEW.updated_at, CURRENT_TIMESTAMP))
                WHERE enrollment_id = OLD.id AND ends_before IS NULL;
                INSERT INTO enrollment_group_dates (enrollment_id, group_id, starts_on)
                SELECT NEW.id, NEW.group_id, date(COALESCE(NEW.updated_at, CURRENT_TIMESTAMP)) WHERE NEW.status = 'active';
            END
            SQL);
    }

    public function down(): void
    {
        foreach (['start', 'guard', 'transition'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS enrollment_attendance_{$trigger}");
        }
        foreach (['attendance_adjustments', 'attendance_justifications', 'attendance_marks', 'attendance_sessions',
            'enrollment_group_dates', 'attendance_non_school_days', 'attendance_period_rules'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('scores', fn (Blueprint $table) => $table->dropColumn('manual_absences_recorded'));
    }
};
