<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11, additive and nullable: a church's start date for the roll-ups (L307.4), the Official Use
 * record on a report (L305.4) and a deposit slip's banking date and amount (L305.2). Existing rows keep
 * nulls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('churches', function (Blueprint $table) {
            $table->date('treasury_live_from')->nullable()->after('sort');
        });
        Schema::table('submissions', function (Blueprint $table) {
            $table->json('conference_receipt')->nullable();
        });
        Schema::table('attachments', function (Blueprint $table) {
            $table->date('banking_date')->nullable();
            $table->decimal('amount', 20, 4)->nullable();
            $table->string('currency_code', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropColumn(['banking_date', 'amount', 'currency_code']);
        });
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn('conference_receipt');
        });
        Schema::table('churches', function (Blueprint $table) {
            $table->dropColumn('treasury_live_from');
        });
    }
};
