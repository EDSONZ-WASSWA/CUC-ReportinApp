<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L207.1: the tokens deleted when an account is deactivated or rejected, kept by their sha256 hash
 * (the value Sanctum stores in personal_access_tokens.token) so a request still bearing one answers
 * `401 account_deactivated` or `account_rejected` instead of the plain 401, and the app wipes that
 * person's local data. Pruned like a log after 180 days (model:prune), so no soft deletes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revoked_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('token_hash', 64)->index();
            $table->string('reason', 20);
            $table->timestamp('revoked_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revoked_tokens');
    }
};
