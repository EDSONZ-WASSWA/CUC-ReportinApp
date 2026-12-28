<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L239: every token is one session, with its client, its class (which sets its idle limit), the
 * sha256 of the device id and what the device list shows. Tokens from before phase 9 keep NULL and
 * are read as web sessions of the strictest class (L256.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('client', 10)->nullable()->after('abilities');
            $table->string('session_class', 12)->nullable()->after('client');
            $table->char('device_id_hash', 64)->nullable()->after('session_class');
            $table->string('label', 100)->nullable()->after('device_id_hash');
            $table->string('ip_hint', 45)->nullable()->after('label');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['client', 'session_class', 'device_id_hash', 'label', 'ip_hint']);
        });
    }
};
