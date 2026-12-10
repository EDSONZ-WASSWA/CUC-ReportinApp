<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Web Push needs the subscription keys (p256dh/auth) alongside the endpoint. */
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->json('keys')->nullable()->after('token');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->dropColumn('keys');
        });
    }
};
