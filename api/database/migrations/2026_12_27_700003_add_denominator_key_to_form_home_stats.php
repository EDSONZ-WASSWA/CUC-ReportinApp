<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L198: a `ratio` Home statistic divides two number fields of one form; `field_key` is the numerator
 * and `denominator_key` the denominator. NULL for every other kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_home_stats', function (Blueprint $table) {
            $table->string('denominator_key', 191)->nullable()->after('field_key');
        });
    }

    public function down(): void
    {
        // A ratio cannot stand without its denominator: those rows are retired first.
        DB::table('form_home_stats')->where('kind', 'ratio')->whereNull('deleted_at')->update(['deleted_at' => now()]);
        Schema::table('form_home_stats', function (Blueprint $table) {
            $table->dropColumn('denominator_key');
        });
    }
};
