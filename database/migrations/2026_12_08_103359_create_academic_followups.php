<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_alert_settings', function (Blueprint $table) {
            $table->foreignId('academic_year_id')->primary()->constrained();
            $table->boolean('low_scores');
            $table->unsignedTinyInteger('pending_threshold')->nullable();
            $table->unsignedTinyInteger('failed_threshold')->nullable();
            $table->decimal('decline_threshold', 3, 1)->nullable();
            $table->unsignedSmallInteger('absence_threshold')->nullable();
        });
        Schema::create('academic_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained();
            $table->foreignId('enrollment_id')->constrained();
            $table->string('scope', 64);
            $table->string('rule', 24);
            $table->string('status', 20);
            $table->text('observation')->nullable();
            $table->unsignedBigInteger('responsible_id');
            $table->string('responsible_name');
            $table->timestamp('updated_at');
            $table->unique(['period_id', 'enrollment_id', 'scope', 'rule'], 'academic_followup_scope');
        });
        Schema::table('enrollments', fn (Blueprint $table) => $table->index(['academic_year_id', 'status', 'group_id'], 'statistics_enrollments'));
    }

    public function down(): void
    {
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropIndex('statistics_enrollments'));
        Schema::dropIfExists('academic_followups');
        Schema::dropIfExists('academic_alert_settings');
    }
};
