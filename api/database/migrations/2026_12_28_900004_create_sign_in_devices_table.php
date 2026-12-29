<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L239.4: the devices an account has signed in from, by the sha256 of the device id the app keeps,
 * so a sign-in from a new one is told to the user. No soft deletes, like personal_access_tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_in_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->char('device_id_hash', 64);
            $table->string('client', 10);
            $table->string('label', 100)->nullable();
            // Explicit defaults: on MariaDB without explicit_defaults_for_timestamp the first NOT NULL
            // timestamp would get ON UPDATE CURRENT_TIMESTAMP and the second a zero default.
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->timestamps();
            $table->unique(['user_id', 'device_id_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_devices');
    }
};
