<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 part 7 (L253): the IT admin's support log. The description and the resolution are the
 * IT admin's own words and never go into the audit log; no report content (the form warns).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->string('title', 200);
            $table->string('category', 20);
            $table->string('status', 16)->default('open');
            $table->text('description')->nullable();
            $table->text('resolution')->nullable();
            $table->foreignId('reporter_user_id')->nullable()->constrained('users');
            $table->string('reporter_name', 120)->nullable();
            $table->foreignId('account_id')->nullable()->constrained('users');
            $table->string('reference_no', 60)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('escalated_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['conference_id', 'status'], 'support_issues_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_issues');
    }
};
