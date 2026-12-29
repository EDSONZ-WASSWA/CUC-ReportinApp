<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L238: the second step at sign-in. The authenticator secret is kept encrypted with the app key; the
 * recovery codes only as HMAC-SHA256 hashes. Existing accounts get nothing: a required account enrols
 * at its next sign-in (L238.6, no grace period).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('totp_secret')->nullable()->after('password_temporary_until');
            $table->timestamp('totp_confirmed_at')->nullable()->after('totp_secret');
            $table->unsignedBigInteger('totp_last_step')->nullable()->after('totp_confirmed_at');
            $table->text('totp_pending_secret')->nullable()->after('totp_last_step');
            $table->timestamp('totp_pending_until')->nullable()->after('totp_pending_secret');
            $table->unsignedTinyInteger('totp_pending_attempts')->default(0)->after('totp_pending_until');
            $table->json('recovery_codes')->nullable()->after('totp_pending_attempts');
            $table->timestamp('email_fallback_blocked_until')->nullable()->after('recovery_codes');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'totp_secret', 'totp_confirmed_at', 'totp_last_step', 'totp_pending_secret', 'totp_pending_until',
                'totp_pending_attempts', 'recovery_codes', 'email_fallback_blocked_until',
            ]);
        });
    }
};
