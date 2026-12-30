<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L271.2): what security:scan found, stored once per rule, subject and window, and the
 * owner's review. The rules only flag; they never lock an account. `conference_id` without a
 * global scope, as audit_logs (L260.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained()->nullOnDelete();
            $table->string('rule', 30);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_hint', 45)->nullable();
            $table->string('window_key', 13);
            $table->char('dedupe_hash', 64)->unique();
            $table->timestamp('found_at')->useCurrent();
            $table->json('details');
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->string('review_note', 1000)->nullable();
            $table->timestamps();
            $table->index(['reviewed_at', 'found_at'], 'security_findings_review_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_findings');
    }
};
