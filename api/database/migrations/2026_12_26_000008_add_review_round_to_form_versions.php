<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review fixes P5R-05 and P5R-16 (D27, D45, L148). A version counts its submissions for review
 * (`review_round`) and keeps the checksum it was last submitted with (`submitted_checksum`); an
 * approval records the round it decided on and the current period of the version's cycle then.
 * An approval counts for publishing only in its own round, so a withdraw and resubmit needs a
 * fresh one, and a current-period approval given in an earlier period is stale.
 *
 * Existing rows: a version already submitted is in round 1 and so are its approvals; a version in
 * review was submitted with its current checksum. No frozen column of a published version changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_versions', function (Blueprint $table) {
            $table->unsignedInteger('review_round')->default(0)->after('submitted_by');
            $table->char('submitted_checksum', 64)->nullable()->after('review_round');
        });
        Schema::table('form_version_approvals', function (Blueprint $table) {
            $table->unsignedInteger('review_round')->default(0)->after('checksum');
            $table->foreignId('current_period_id')->nullable()->after('decided_at')->constrained('periods');
        });

        DB::table('form_versions')->whereNotNull('submitted_at')->update(['review_round' => 1]);
        DB::table('form_versions')->where('state', 'in_review')->whereNull('published_at')
            ->update(['submitted_checksum' => DB::raw('checksum')]);
        DB::table('form_version_approvals')->update(['review_round' => 1]);
    }

    public function down(): void
    {
        Schema::table('form_version_approvals', function (Blueprint $table) {
            $table->dropForeign(['current_period_id']);
            $table->dropColumn(['review_round', 'current_period_id']);
        });
        Schema::table('form_versions', function (Blueprint $table) {
            $table->dropColumn(['review_round', 'submitted_checksum']);
        });
    }
};
