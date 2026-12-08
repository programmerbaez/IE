<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->string('name');
            $table->string('days');
            $table->unsignedSmallInteger('starts');
            $table->unsignedSmallInteger('ends');
            $table->unique(['academic_year_id', 'name']);
        });
        Schema::create('school_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_shift_id')->constrained();
            $table->string('name');
            $table->unsignedSmallInteger('starts');
            $table->unsignedSmallInteger('ends');
            $table->boolean('is_break');
            $table->unique(['school_shift_id', 'starts']);
        });
        Schema::create('school_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->foreignId('group_id')->nullable()->constrained();
            $table->string('name');
            $table->unique(['academic_year_id', 'name']);
        });
        Schema::create('school_availability', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->foreignId('teacher_id')->constrained();
            $table->unsignedTinyInteger('weekday');
            $table->unsignedSmallInteger('starts');
            $table->unsignedSmallInteger('ends');
            $table->boolean('available');
            $table->unique(['academic_year_id', 'teacher_id', 'weekday', 'starts', 'ends', 'available'], 'teacher_availability_window');
        });
        Schema::create('timetable_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->constrained();
            $table->string('name');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('ends_override')->nullable();
            $table->unsignedTinyInteger('hour_minutes');
            $table->string('state')->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->index(['academic_year_id', 'state', 'starts_on']);
        });
        Schema::create('timetable_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('timetable_version_id')->constrained();
            $table->foreignId('assignment_id')->constrained('teacher_subject_group');
            $table->foreignId('group_id')->constrained();
            $table->foreignId('teacher_id')->constrained();
            $table->foreignId('subject_id')->constrained();
            $table->foreignId('school_block_id')->constrained();
            $table->foreignId('school_room_id')->nullable()->constrained();
            $table->unsignedTinyInteger('weekday');
            $table->unsignedSmallInteger('starts');
            $table->unsignedSmallInteger('ends');
            $table->unique(['timetable_version_id', 'group_id', 'weekday', 'starts']);
            $table->index(['teacher_id', 'weekday', 'starts']);
        });
        Schema::create('timetable_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('timetable_entry_id')->constrained();
            $table->date('day');
            $table->foreignId('teacher_id')->nullable()->constrained();
            $table->boolean('cancelled');
            $table->string('reason', 500);
            $table->unique(['timetable_entry_id', 'day']);
        });
        DB::statement('ALTER TABLE attendance_sessions ADD COLUMN timetable_entry_id INTEGER REFERENCES timetable_entries(id)');
        DB::statement('CREATE UNIQUE INDEX attendance_timetable_day ON attendance_sessions(timetable_entry_id, day)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX attendance_timetable_day');
        DB::statement('ALTER TABLE attendance_sessions DROP COLUMN timetable_entry_id');
        foreach (['timetable_exceptions', 'timetable_entries', 'timetable_versions', 'school_availability', 'school_rooms', 'school_blocks', 'school_shifts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
