<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L274.3): maintenance mode with a message, kept in the database. `artisan down` is not
 * used: it would stop the portal and the scheduler too. On while a row has no ended_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_windows', function (Blueprint $table) {
            $table->id();
            $table->json('message');
            $table->timestamp('starts_at')->useCurrent();
            $table->timestamp('expected_end_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users');
            $table->foreignId('ended_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index('ended_at', 'maintenance_windows_ended_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
    }
};
