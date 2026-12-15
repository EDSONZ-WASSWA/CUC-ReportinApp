<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * District-first reporting: clean display names for lists/filters, per-church row
 * status inside a district submission, and officer waivers for missed months.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forms', function (Blueprint $table) {
            $table->string('display_name')->nullable()->after('name');
        });

        Schema::create('submission_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('submission_id')->constrained();
            $table->foreignId('church_id')->constrained();
            $table->string('status', 16)->default('not_started'); // not_started|in_progress|filled|needs_correction
            $table->decimal('completeness_pct', 5, 2)->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamp('row_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['submission_id', 'church_id', 'alive_key']);
        });

        Schema::create('period_waivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('district_id')->constrained();
            $table->foreignId('form_id')->constrained();
            $table->foreignId('period_id')->constrained();
            $table->text('reason');
            $table->foreignId('granted_by')->constrained('users');
            $table->timestamp('granted_at')->useCurrent();
            $table->timestamps();
            $table->softDeletes();
            $table->unsignedTinyInteger('alive_key')->nullable()->storedAs('if(deleted_at is null, 1, null)');
            $table->unique(['district_id', 'form_id', 'period_id', 'alive_key'], 'waivers_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('period_waivers');
        Schema::dropIfExists('submission_rows');
        Schema::table('forms', function (Blueprint $table) {
            $table->dropColumn('display_name');
        });
    }
};
