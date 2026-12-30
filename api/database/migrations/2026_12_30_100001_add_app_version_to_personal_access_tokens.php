<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L270.5): the app version a session was last used with, from `X-App-Version`, so the
 * portal can count the people on each version. Written at sign-in and only when it changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('app_version', 20)->nullable()->after('ip_hint');
            $table->string('app_build', 40)->nullable()->after('app_version');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['app_version', 'app_build']);
        });
    }
};
