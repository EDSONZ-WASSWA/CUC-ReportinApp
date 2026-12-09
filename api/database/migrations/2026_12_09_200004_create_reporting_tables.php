<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Submissions and everything hanging off them. */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * One report: a form, for a period, about one subject (a district or a zone).
         * subject_key is generated ('district:<id>' / 'zone:<id>') and never NULL. The unique index runs
         * over it because MySQL lets duplicate NULLs through a unique index over nullable columns.
         * alive_key keeps soft-deleted rows from blocking (only the admin purge removes rows for good).
         */
        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('form_id')->constrained();
            $table->foreignId('form_version_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->string('subject_type', 16);
            $table->foreignId('district_id')->nullable()->constrained();
            $table->foreignId('zone_id')->nullable()->constrained();
            $table->string('subject_key', 64)->storedAs(
                "concat(subject_type, ':', if(subject_type = 'district', district_id, zone_id))"
            );
            $table->string('status', 16)->default('draft');
            $table->json('answers')->nullable();
            $table->unsignedInteger('answers_version')->default(1);
            $table->boolean('is_late')->default(false);
            $table->decimal('completeness_pct', 5, 2)->default(0);
            $table->string('reference_no', 64)->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['form_id', 'period_id', 'subject_key', 'alive_key'], 'submissions_subject_unique');
            $table->unique(['conference_id', 'reference_no'], 'submissions_reference_unique');
            $table->index(['district_id', 'period_id']);
        });

        Schema::create('submission_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->string('action', 16);
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['submission_id', 'version']);
        });

        Schema::create('draft_field_edits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained();
            $table->string('field_path');
            $table->foreignId('user_id')->constrained();
            $table->timestamp('edited_at')->useCurrent();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['submission_id', 'edited_at']);
        });

        /** Flat figures that every dashboard and export reads (never the raw answers JSON). */
        Schema::create('metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained();
            $table->foreignId('form_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->foreignId('district_id')->nullable()->constrained();
            $table->foreignId('zone_id')->nullable()->constrained();
            $table->foreignId('church_id')->nullable()->constrained();
            $table->string('field_key', 128);
            $table->string('row_key', 128)->nullable();
            $table->decimal('value_num', 20, 4)->nullable();
            $table->text('value_text')->nullable();
            $table->string('currency_code', 8)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['conference_id', 'form_id', 'period_id', 'field_key'], 'metrics_lookup_index');
            $table->index(['district_id', 'period_id']);
            $table->index('submission_id');
        });

        Schema::create('corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained();
            $table->foreignId('requested_by')->constrained('users');
            $table->text('note');
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained();
            $table->string('field_key', 128);
            $table->string('path');
            $table->string('mime', 128);
            $table->unsignedInteger('size');
            $table->char('checksum', 64);
            $table->foreignId('uploaded_by')->constrained('users');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('corrections');
        Schema::dropIfExists('metrics');
        Schema::dropIfExists('draft_field_edits');
        Schema::dropIfExists('submission_revisions');
        Schema::dropIfExists('submissions');
    }
};
