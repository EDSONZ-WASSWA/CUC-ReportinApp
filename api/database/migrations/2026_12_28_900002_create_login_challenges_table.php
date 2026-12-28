<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L238.3: the right password of an enrolled account returns a short challenge, never a token. Only
 * the challenge's sha256 is kept, and the email code's HMAC. No soft deletes: the rows hold secrets
 * that must be gone once deleted; they are pruned a day after they expire.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->char('token_hash', 64)->unique();
            $table->string('client', 10);
            $table->char('device_id_hash', 64)->nullable();
            $table->string('device_name', 100)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->char('email_code_hash', 64)->nullable();
            $table->timestamp('email_code_expires_at')->nullable();
            // An explicit default: on MariaDB without explicit_defaults_for_timestamp a NOT NULL
            // timestamp gets a zero default (refused in strict mode) or, as the first, ON UPDATE.
            $table->timestamp('expires_at')->useCurrent()->index();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_challenges');
    }
};
