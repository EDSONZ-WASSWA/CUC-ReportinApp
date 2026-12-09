<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * conference_id is NULL only for the global Platform Owner. MySQL treats NULLs as distinct in
         * unique indexes, so uniqueness runs over conference_key (0 for "no conference") instead, and
         * over alive_key so a soft-deleted account never blocks a new one. Email uniqueness is
         * case-insensitive through the utf8mb4_unicode_ci collation; phones are stored normalised.
         */
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('email');
            $table->string('password');
            $table->string('status', 16)->default('pending');
            $table->string('language', 8)->default('en');
            $table->string('theme', 16)->default('system');
            $table->boolean('lite_look')->default(false);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('policy_accepted_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedBigInteger('conference_key')->storedAs('coalesce(conference_id, 0)');
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['conference_key', 'email', 'alive_key'], 'users_conference_email_unique');
            $table->unique(['conference_key', 'phone', 'alive_key'], 'users_conference_phone_unique');
            $table->index(['conference_id', 'status']);
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
