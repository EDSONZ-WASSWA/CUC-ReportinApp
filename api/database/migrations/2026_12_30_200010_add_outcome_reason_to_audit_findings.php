<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11 (L336.9): why a confirmed finding closed `not_applied` when that is not the treasurer's
 * dispute or a finding without a correction: `row_removed`, the row its correction names was no
 * longer in the report. Existing findings keep null; none closed that way before (L336.8 refused
 * such a confirmation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_findings', function (Blueprint $table) {
            $table->string('outcome_reason', 20)->nullable()->after('outcome');
        });
    }

    public function down(): void
    {
        Schema::table('audit_findings', function (Blueprint $table) {
            $table->dropColumn('outcome_reason');
        });
    }
};
