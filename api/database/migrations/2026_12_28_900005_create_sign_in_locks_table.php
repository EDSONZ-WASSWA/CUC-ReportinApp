<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L240.2: growing lockouts, per sign-in identifier (known and unknown alike) and per account for the
 * second step. The failure counts within 15 minutes stay in the rate limiter; this table keeps the
 * lock and how far it has grown. No soft deletes: an unlock clears the lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_in_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('scope', 12);
            $table->char('key_hash', 64);
            $table->unsignedTinyInteger('level')->default(0);
            $table->timestamp('locked_until')->nullable()->index();
            $table->timestamp('last_locked_at')->nullable();
            $table->timestamps();
            $table->unique(['scope', 'key_hash']);
            $table->index(['user_id', 'locked_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_locks');
    }
};
