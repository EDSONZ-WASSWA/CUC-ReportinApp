<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11 (L310, D51): church auditors' assignments to churches or districts, their findings with
 * the treasurer's answer and the pastor's confirmation, and the periods they marked "Audited".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auditor_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('church_id')->nullable()->constrained('churches');
            $table->foreignId('district_id')->nullable()->constrained('districts');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->foreignId('assigned_by')->constrained('users');
            // L310.2 (L265.10): an IT admin's assignment waits for the Executive Treasurer, 7 days at most.
            $table->timestamp('lapses_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('declined_at')->nullable();
            $table->timestamp('lapsed_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['conference_id', 'user_id'], 'auditor_assignments_user_index');
        });

        Schema::create('audit_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained('submissions');
            $table->foreignId('church_id')->constrained('churches');
            $table->string('path', 200)->nullable();
            $table->text('note');
            $table->json('correction')->nullable();
            $table->string('status', 10)->default('open');
            $table->string('outcome', 12)->nullable();
            $table->foreignId('raised_by')->constrained('users');
            $table->foreignId('answered_by')->nullable()->constrained('users');
            $table->timestamp('answered_at')->nullable();
            $table->string('answer_response', 8)->nullable();
            $table->text('answer_note')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('confirmed_at')->nullable();
            $table->text('confirm_note')->nullable();
            $table->unsignedInteger('revision_version')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['church_id', 'status'], 'audit_findings_church_status_index');
        });

        Schema::create('audited_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('church_id')->constrained('churches');
            $table->foreignId('period_id')->constrained('periods');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('auditor_id')->constrained('users');
            $table->timestamp('audited_at')->useCurrent();
            $table->string('note', 1000)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['church_id', 'period_id', 'alive_key'], 'audited_periods_unique');
            $table->index(['church_id', 'starts_on', 'ends_on'], 'audited_periods_dates_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audited_periods');
        Schema::dropIfExists('audit_findings');
        Schema::dropIfExists('auditor_assignments');
    }
};
