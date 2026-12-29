<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L268.5): the server's load, memory and disks every 5 minutes; the database and
 * storage/app sizes hourly. A value the host hides is null, never an error. Platform-wide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_samples', function (Blueprint $table) {
            $table->id();
            $table->timestamp('at')->useCurrent();
            $table->decimal('load_1', 8, 2)->nullable();
            $table->decimal('load_5', 8, 2)->nullable();
            $table->decimal('load_15', 8, 2)->nullable();
            $table->unsignedInteger('memory_total_mb')->nullable();
            $table->unsignedInteger('memory_available_mb')->nullable();
            $table->json('disks')->nullable();
            $table->unsignedBigInteger('database_bytes')->nullable();
            $table->unsignedBigInteger('storage_app_bytes')->nullable();
            $table->timestamps();
            $table->index('at', 'server_samples_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_samples');
    }
};
