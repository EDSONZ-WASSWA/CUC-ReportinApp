<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L268.2, L268.4, D90): the request lines summed per route pattern, method and hour, with
 * a duration histogram the percentiles are read from. Platform-wide (no conference); no soft
 * deletes: pruned after 400 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_stats_hourly', function (Blueprint $table) {
            $table->id();
            // L257.5: an explicit default, so MariaDB adds no ON UPDATE to the first timestamp.
            $table->timestamp('hour')->useCurrent();
            $table->string('method', 8);
            $table->string('route', 191);
            $table->unsignedInteger('count')->default(0);
            $table->unsignedInteger('count_4xx')->default(0);
            $table->unsignedInteger('count_5xx')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedInteger('max_ms')->default(0);
            foreach (['le_100', 'le_250', 'le_500', 'le_1000', 'le_2500', 'le_5000', 'over_5000'] as $bucket) {
                $table->unsignedInteger($bucket)->default(0);
            }
            $table->timestamps();
            $table->unique(['hour', 'method', 'route'], 'request_stats_hourly_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_stats_hourly');
    }
};
