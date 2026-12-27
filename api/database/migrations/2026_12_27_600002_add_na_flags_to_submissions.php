<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L190: a report keeps its "not applicable" marks. `na_flags` holds `{"<field key>": true}` or,
 * inside a `blocks` section, `{"<section>.<block>.<field>": true}`; only fields whose definition has
 * `na: true` are kept. Existing rows get NULL: no mark was ever stored before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->json('na_flags')->nullable()->after('answers');
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn('na_flags');
        });
    }
};
