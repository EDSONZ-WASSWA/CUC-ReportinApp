<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L265.2: an officer assistant's seat and a delegation take effect only when the officer named in
 * them confirms. A new row is `pending` (fail closed) and lapses at `lapses_at`; `decided_at` is
 * when the officer answered or it lapsed. The seats and delegations live before this stay live:
 * they are set `confirmed`, decided when they were made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('officer_assistants', function (Blueprint $table) {
            $table->string('confirmation', 12)->default('pending')->after('permissions');
            $table->foreignId('prepared_by')->nullable()->after('confirmation')->constrained('users');
            $table->timestamp('lapses_at')->nullable()->after('prepared_by');
            $table->timestamp('decided_at')->nullable()->after('lapses_at');
            $table->index(['conference_id', 'confirmation'], 'officer_assistants_confirmation_index');
        });
        Schema::table('delegations', function (Blueprint $table) {
            $table->string('confirmation', 12)->default('pending')->after('revoked_at');
            $table->timestamp('lapses_at')->nullable()->after('confirmation');
            $table->timestamp('decided_at')->nullable()->after('lapses_at');
            $table->index(['conference_id', 'confirmation'], 'delegations_confirmation_index');
        });

        DB::table('officer_assistants')->update(['confirmation' => 'confirmed', 'decided_at' => DB::raw('created_at')]);
        DB::table('delegations')->update(['confirmation' => 'confirmed', 'decided_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('delegations', function (Blueprint $table) {
            $table->dropIndex('delegations_confirmation_index');
            $table->dropColumn(['confirmation', 'lapses_at', 'decided_at']);
        });
        Schema::table('officer_assistants', function (Blueprint $table) {
            $table->dropIndex('officer_assistants_confirmation_index');
            $table->dropConstrainedForeignId('prepared_by');
            $table->dropColumn(['confirmation', 'lapses_at', 'decided_at']);
        });
    }
};
