<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L270.6): the offline queue's health per session, from POST /me/sync-health: counts,
 * ages and the last error code only, never what is queued. One row per token, gone with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_sync_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('token_id')->unique()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->string('client', 10);
            $table->string('app_version', 20)->nullable();
            $table->string('app_build', 40)->nullable();
            $table->unsignedInteger('queued')->default(0);
            $table->timestamp('oldest_queued_at')->nullable();
            $table->unsignedInteger('failed')->default(0);
            $table->string('last_error_code', 60)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('reported_at')->useCurrent();
            $table->timestamps();
            $table->index(['conference_id', 'reported_at'], 'device_sync_states_reported_index');
            $table->index('user_id', 'device_sync_states_user_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_sync_states');
    }
};
