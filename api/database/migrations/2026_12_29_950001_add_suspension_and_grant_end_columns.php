<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 part 5. L246.4: a suspension runs until a date (its last day, conference time) with a
 * reason; `users.status` takes `suspended` in its existing varchar(16). L247.2: a live edit grant
 * can be ended early, recorded with who ended it. Additive: existing rows keep nulls (no account is
 * suspended, no grant was ended early).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('suspended_until')->nullable()->after('status');
            $table->string('suspension_reason', 500)->nullable()->after('suspended_until');
        });
        Schema::table('edit_requests', function (Blueprint $table) {
            $table->timestamp('ended_at')->nullable()->after('grant_ends_at');
            $table->foreignId('ended_by')->nullable()->after('ended_at')->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('edit_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ended_by');
            $table->dropColumn('ended_at');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspended_until', 'suspension_reason']);
        });
    }
};
