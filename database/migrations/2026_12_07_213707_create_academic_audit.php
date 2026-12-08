<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FIELDS = [
        'scores' => ['enrollment_id', 'subject_id', 'period_id', 'numeric_score', 'absences', 'observation'],
        'director_observations' => ['enrollment_id', 'period_id', 'behavior_score', 'general_observation'],
        'periods' => ['academic_year_id', 'name', 'number', 'weight', 'is_active'],
        'academic_years' => ['year', 'is_current'],
        'enrollments' => ['student_id', 'group_id', 'academic_year_id', 'status'],
        'teacher_subject_group' => ['teacher_id', 'subject_id', 'group_id', 'academic_year_id'],
        'grade_subject' => ['grade_id', 'subject_id', 'weekly_hours'],
        'groups' => ['grade_id', 'academic_year_id', 'code', 'director_teacher_id'],
        'users' => ['name', 'role', 'is_active'],
        'teachers' => ['user_id', 'specialty', 'title'],
        'grades' => ['name', 'numeric_level'],
        'subjects' => ['name', 'code', 'area_name'],
        'students' => ['status'],
    ];

    public function up(): void
    {
        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name');
            $table->string('action');
            $table->string('entity');
            $table->unsignedBigInteger('entity_id');
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('occurred_at');
            $table->unsignedBigInteger('before_group_id')->nullable()->index();
            $table->unsignedBigInteger('group_id')->nullable()->index();
            $table->unsignedBigInteger('period_id')->nullable()->index();
            $table->json('academic_context');
            $table->uuid('correlation_id')->index();
            $table->unsignedInteger('batch_size')->default(1);
            $table->index(['entity', 'entity_id', 'id']);
            $table->index(['actor_id', 'occurred_at']);
            $table->index(['occurred_at', 'id']);
        });

        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER audit_entries_read_only_{$operation} BEFORE {$operation} ON audit_entries
                BEGIN
                    SELECT RAISE(ABORT, 'Audit entries are read-only');
                END
                SQL);
        }

        Schema::create('audit_operation_context', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('actor_id');
            $table->string('actor_name');
            $table->text('reason')->nullable();
            $table->uuid('correlation_id');
            $table->unsignedInteger('batch_size');
        });

        Schema::table('periods', function (Blueprint $table) {
            $table->timestamp('consolidated_at')->nullable();
        });
        Schema::table('academic_years', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable();
        });

        DB::statement(<<<'SQL'
            UPDATE academic_years SET closed_at = CURRENT_TIMESTAMP
            WHERE is_current = 0 AND (
                year < (SELECT year FROM academic_years WHERE is_current = 1)
                OR id IN (SELECT academic_year_id FROM periods WHERE id IN (SELECT period_id FROM scores UNION SELECT period_id FROM director_observations))
            )
            SQL);
        DB::statement(<<<'SQL'
            UPDATE periods SET consolidated_at = CURRENT_TIMESTAMP
            WHERE (
                is_active = 0 AND (
                    EXISTS (SELECT 1 FROM periods AS open WHERE open.academic_year_id = periods.academic_year_id
                        AND open.is_active = 1 AND open.number > periods.number)
                    OR id IN (SELECT period_id FROM scores UNION SELECT period_id FROM director_observations)
                )
            ) OR (
                is_active = 1 AND academic_year_id IN (SELECT id FROM academic_years WHERE closed_at IS NOT NULL)
            )
            SQL);

        foreach (['scores', 'director_observations'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedInteger('revision')->default(1);
            });
            $changed = $this->changed(self::FIELDS[$table]);
            DB::unprepared(<<<SQL
                CREATE TRIGGER academic_revision_{$table} AFTER UPDATE ON {$table}
                WHEN {$changed} AND NEW.revision = OLD.revision
                BEGIN
                    UPDATE {$table} SET revision = OLD.revision + 1 WHERE id = NEW.id;
                END
                SQL);
        }

        foreach (['periods' => ['is_active', 'consolidated_at'], 'academic_years' => ['is_current', 'closed_at']] as $table => [$state, $marker]) {
            $consolidatePeriods = $table === 'academic_years'
                ? 'UPDATE periods SET consolidated_at = CURRENT_TIMESTAMP WHERE academic_year_id = NEW.id AND is_active = 1 AND consolidated_at IS NULL;'
                : '';
            DB::unprepared(<<<SQL
                CREATE TRIGGER academic_close_{$table} AFTER UPDATE OF {$state} ON {$table}
                WHEN OLD.{$state} = 1 AND NEW.{$state} = 0
                BEGIN
                    UPDATE {$table} SET {$marker} = COALESCE(OLD.{$marker}, CURRENT_TIMESTAMP) WHERE id = NEW.id;
                    {$consolidatePeriods}
                END
                SQL);
        }

        foreach (self::FIELDS as $table => $fields) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
                $this->createAuditTrigger($table, $fields, $operation);
            }
        }
    }

    private function createAuditTrigger(string $table, array $fields, string $operation): void
    {
        $name = strtolower($operation);
        $hasBefore = $operation !== 'INSERT';
        $hasAfter = $operation !== 'DELETE';
        $row = $hasAfter ? 'NEW' : 'OLD';
        $before = $hasBefore ? $this->snapshot($fields, 'OLD') : 'NULL';
        $after = $hasAfter ? $this->snapshot($fields, 'NEW') : 'NULL';
        $beforeGroup = $hasBefore ? $this->groupId($table, 'OLD') : 'NULL';
        $afterGroup = $this->groupId($table, $row);
        $period = match ($table) {
            'scores', 'director_observations' => "{$row}.period_id",
            'periods' => "{$row}.id",
            default => 'NULL',
        };
        $year = match ($table) {
            'scores', 'director_observations' => "(SELECT academic_year_id FROM periods WHERE id = {$row}.period_id)",
            'periods', 'groups', 'enrollments', 'teacher_subject_group' => "{$row}.academic_year_id",
            'academic_years' => "{$row}.id",
            default => 'NULL',
        };
        $yearLabel = $table === 'academic_years' ? "{$row}.year" : "(SELECT year FROM academic_years WHERE id = {$year})";
        $groupLabel = $table === 'groups' ? "{$row}.code" : "(SELECT code FROM groups WHERE id = {$afterGroup})";
        $previousGroupLabel = $table === 'groups' && $hasBefore ? 'OLD.code' : "(SELECT code FROM groups WHERE id = {$beforeGroup})";
        $periodNumber = $table === 'periods' ? "{$row}.number" : "(SELECT number FROM periods WHERE id = {$period})";
        $action = $this->action($table, $operation);
        $when = $operation === 'UPDATE' ? 'WHEN '.$this->changed($fields) : '';

        DB::unprepared(<<<SQL
            CREATE TRIGGER audit_{$table}_{$name} AFTER {$operation} ON {$table}
            {$when}
            BEGIN
                INSERT INTO audit_entries (
                    actor_id, actor_name, action, entity, entity_id, before_values, after_values, reason,
                    occurred_at, before_group_id, group_id, period_id, academic_context, correlation_id, batch_size
                ) VALUES (
                    (SELECT actor_id FROM audit_operation_context WHERE id = 1),
                    COALESCE((SELECT actor_name FROM audit_operation_context WHERE id = 1), 'Sistema'),
                    {$action}, '{$table}', {$row}.id, {$before}, {$after},
                    (SELECT reason FROM audit_operation_context WHERE id = 1),
                    strftime('%Y-%m-%d %H:%M:%f', 'now'), {$beforeGroup}, {$afterGroup}, {$period},
                    json_object(
                        'academic_year_id', {$year},
                        'year', {$yearLabel},
                        'previous_group_code', {$previousGroupLabel},
                        'group_code', {$groupLabel},
                        'period_number', {$periodNumber}
                    ),
                    COALESCE((SELECT correlation_id FROM audit_operation_context WHERE id = 1), lower(hex(randomblob(16)))),
                    COALESCE((SELECT batch_size FROM audit_operation_context WHERE id = 1), 1)
                );
            END
            SQL);
    }

    private function snapshot(array $fields, string $row): string
    {
        return 'json_object('.implode(', ', array_map(fn (string $field): string => "'{$field}', {$row}.{$field}", $fields)).')';
    }

    private function changed(array $fields): string
    {
        return implode(' OR ', array_map(fn (string $field): string => "OLD.{$field} IS NOT NEW.{$field}", $fields));
    }

    private function groupId(string $table, string $row): string
    {
        return match ($table) {
            'scores', 'director_observations' => "(SELECT group_id FROM enrollments WHERE id = {$row}.enrollment_id)",
            'enrollments', 'teacher_subject_group' => "{$row}.group_id",
            'groups' => "{$row}.id",
            default => 'NULL',
        };
    }

    private function action(string $table, string $operation): string
    {
        if ($operation === 'DELETE') {
            return "'delete'";
        }
        if ($operation === 'INSERT') {
            return "'create'";
        }

        return match ($table) {
            'periods' => "CASE WHEN OLD.is_active > NEW.is_active THEN 'close'
                WHEN OLD.is_active < NEW.is_active AND OLD.consolidated_at IS NOT NULL THEN 'reopen'
                WHEN OLD.is_active < NEW.is_active THEN 'open'
                WHEN OLD.weight IS NOT NEW.weight THEN 'weight' ELSE 'update' END",
            'academic_years' => "CASE WHEN OLD.is_current > NEW.is_current THEN 'close'
                WHEN OLD.is_current < NEW.is_current AND OLD.closed_at IS NOT NULL THEN 'reopen'
                WHEN OLD.is_current < NEW.is_current THEN 'open' ELSE 'update' END",
            'enrollments' => "CASE WHEN OLD.status IS NOT NEW.status AND NEW.status = 'retired' THEN 'retire'
                WHEN OLD.group_id IS NOT NEW.group_id THEN 'transfer' ELSE 'update' END",
            'teacher_subject_group' => "CASE WHEN OLD.teacher_id IS NOT NEW.teacher_id THEN 'reassign' ELSE 'update' END",
            'groups' => "CASE WHEN OLD.director_teacher_id IS NOT NEW.director_teacher_id THEN 'reassign' ELSE 'update' END",
            'users' => "CASE WHEN OLD.role IS NOT NEW.role THEN 'role'
                WHEN OLD.is_active > NEW.is_active THEN 'deactivate'
                WHEN OLD.is_active < NEW.is_active THEN 'activate' ELSE 'update' END",
            default => "'update'",
        };
    }

    public function down(): void
    {
        foreach (array_keys(self::FIELDS) as $table) {
            foreach (['insert', 'update', 'delete'] as $operation) {
                DB::unprepared("DROP TRIGGER IF EXISTS audit_{$table}_{$operation}");
            }
        }
        foreach (['scores', 'director_observations'] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS academic_revision_{$table}");
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('revision'));
        }
        foreach (['periods' => 'consolidated_at', 'academic_years' => 'closed_at'] as $table => $column) {
            DB::unprepared("DROP TRIGGER IF EXISTS academic_close_{$table}");
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
        }
        Schema::dropIfExists('audit_operation_context');
        Schema::dropIfExists('audit_entries');
    }
};
