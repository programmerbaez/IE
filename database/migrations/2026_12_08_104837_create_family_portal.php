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
            $table->boolean('portal_password_required')->default(false);
            $table->unsignedInteger('portal_epoch')->default(0);
        });
        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained();
            $table->foreignId('legacy_student_id')->nullable()->unique()->constrained('students');
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('document_type')->nullable();
            $table->string('document_number')->nullable();
            $table->string('phone')->nullable();
        });
        Schema::create('guardian_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guardian_id')->constrained();
            $table->foreignId('student_id')->constrained();
            $table->string('relationship');
            $table->boolean('is_primary');
            $table->json('permissions');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('issued_by');
            $table->index(['guardian_id', 'student_id', 'revoked_at']);
        });
        Schema::create('portal_student_accounts', function (Blueprint $table) {
            $table->foreignId('student_id')->primary()->constrained();
            $table->foreignId('user_id')->unique()->constrained();
        });
        Schema::create('portal_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->unsignedBigInteger('published_by');
            $table->timestamp('published_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->json('academic_data');
            $table->text('pdf_encoded')->nullable();
            $table->index(['enrollment_id', 'period_id', 'withdrawn_at']);
        });
        DB::statement('CREATE UNIQUE INDEX portal_one_publication ON portal_publications(enrollment_id, period_id) WHERE withdrawn_at IS NULL');
        Schema::create('portal_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_year_id')->nullable()->constrained();
            $table->string('audience');
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('title');
            $table->text('body');
            $table->unsignedBigInteger('author_id');
            $table->string('author_name');
            $table->timestamp('published_at');
            $table->timestamp('expires_at')->nullable();
            $table->index(['audience', 'target_id', 'expires_at']);
        });
        Schema::create('portal_announcement_recipients', function (Blueprint $table) {
            $table->foreignId('announcement_id')->constrained('portal_announcements');
            $table->foreignId('user_id')->constrained();
            $table->primary(['announcement_id', 'user_id']);
        });
        Schema::create('portal_notice_reads', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained();
            $table->foreignId('student_id')->constrained();
            $table->string('notice', 100);
            $table->timestamp('read_at');
            $table->primary(['user_id', 'student_id', 'notice']);
        });
        DB::statement("CREATE UNIQUE INDEX portal_announcement_read_once ON portal_notice_reads(user_id, notice) WHERE substr(notice, 1, 13) = 'announcement-'");
        DB::statement(<<<'SQL'
            INSERT INTO guardians (legacy_student_id, first_name, phone)
            SELECT id, COALESCE(NULLIF(trim(guardian_name), ''), 'Contacto sin nombre'), NULLIF(trim(guardian_phone), '')
            FROM students WHERE NULLIF(trim(guardian_name), '') IS NOT NULL OR NULLIF(trim(guardian_phone), '') IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        foreach (['portal_notice_reads', 'portal_announcement_recipients', 'portal_announcements', 'portal_publications',
            'portal_student_accounts', 'guardian_authorizations', 'guardians'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['portal_password_required', 'portal_epoch']));
    }
};
