<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11 (L307.1): the per-fund totals of each final weekly report, one live row per fund (and per
 * combined group) per report, rewritten in place each time the report becomes final again. Roll-ups
 * are SQL sums over these decimal(20,4) amounts: nothing is summed in floating point.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_week_totals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('church_id')->constrained('churches');
            $table->foreignId('district_id')->nullable()->constrained('districts');
            $table->foreignId('submission_id')->constrained('submissions');
            $table->unsignedInteger('revision_version');
            $table->date('sabbath_on');
            $table->string('line', 8);
            $table->string('fund_key', 40);
            $table->string('kind', 10);
            $table->string('fund_group', 40)->nullable();
            $table->decimal('amount', 20, 4);
            $table->decimal('remitted', 20, 4);
            $table->decimal('retained', 20, 4);
            $table->string('currency_code', 8);
            $table->boolean('is_final')->default(false);
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['submission_id', 'line', 'fund_key', 'alive_key'], 'treasury_week_totals_line_unique');
            $table->index(['conference_id', 'church_id', 'sabbath_on'], 'treasury_week_totals_church_index');
            $table->index(['conference_id', 'sabbath_on'], 'treasury_week_totals_sabbath_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_week_totals');
    }
};
