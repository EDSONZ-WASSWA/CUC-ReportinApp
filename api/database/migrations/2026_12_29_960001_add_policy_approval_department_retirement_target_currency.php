<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 part 6 (L248, L249, L256.15). Additive:
 * - reporting_policies: who approved a policy, the minute or letter, and the day. Rows written
 *   before an approval was asked for keep nulls.
 * - departments: the first day a unit is no longer listed (as zones, districts and churches, L19).
 * - targets: the currency of the value. Existing rows get their conference's default currency,
 *   the one their value was always read in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reporting_policies', function (Blueprint $table) {
            $table->string('approved_by', 200)->nullable()->after('note');
            $table->string('approval_reference', 100)->nullable()->after('approved_by');
            $table->date('approved_on')->nullable()->after('approval_reference');
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->date('retired_on')->nullable()->after('sort');
        });
        Schema::table('targets', function (Blueprint $table) {
            $table->string('currency', 8)->nullable()->after('value');
        });

        DB::table('targets')->whereNull('currency')->update([
            'currency' => DB::raw('(select c.default_currency from conferences c where c.id = targets.conference_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('targets', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn('retired_on');
        });
        Schema::table('reporting_policies', function (Blueprint $table) {
            $table->dropColumn(['approved_by', 'approval_reference', 'approved_on']);
        });
    }
};
