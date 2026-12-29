<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11 (L303, D32, D47, D93): each church's givers list, with the notice the giver was told and
 * when they agreed; the merges a treasurer proposes and a pastor decides; the access and correction
 * requests the IT admin logs and a pastor or an officer carries out (D2 over D47). No phone and no
 * age group are kept (D93).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('givers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('church_id')->constrained('churches');
            $table->string('name', 120);
            $table->string('name_normalised', 120);
            $table->char('gender', 1);
            $table->unsignedInteger('notice_version');
            $table->timestamp('informed_at')->useCurrent();
            $table->foreignId('added_by')->constrained('users');
            $table->foreignId('merged_into_id')->nullable()->constrained('givers');
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('anonymised_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['church_id', 'name_normalised'], 'givers_church_name_index');
        });

        Schema::create('giver_merge_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('church_id')->constrained('churches');
            $table->foreignId('keep_giver_id')->constrained('givers');
            $table->foreignId('merge_giver_id')->constrained('givers');
            $table->string('status', 12)->default('pending');
            $table->string('note', 500)->nullable();
            $table->foreignId('proposed_by')->constrained('users');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['church_id', 'status'], 'giver_merges_church_status_index');
        });

        Schema::create('giver_rights_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('church_id')->constrained('churches');
            $table->string('type', 12);
            $table->string('giver_name', 120);
            $table->text('details')->nullable();
            $table->string('status', 12)->default('open');
            $table->foreignId('logged_by')->constrained('users');
            $table->foreignId('giver_id')->nullable()->constrained('givers');
            $table->foreignId('handled_by')->nullable()->constrained('users');
            $table->timestamp('handled_at')->nullable();
            $table->string('outcome_note', 1000)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['church_id', 'status'], 'giver_rights_church_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('giver_rights_requests');
        Schema::dropIfExists('giver_merge_proposals');
        Schema::dropIfExists('givers');
    }
};
