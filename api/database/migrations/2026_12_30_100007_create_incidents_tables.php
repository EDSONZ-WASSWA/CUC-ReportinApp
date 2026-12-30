<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (D47, L271.3): the breach checklist. An incident records when it was found, what was
 * affected (categories, never the data) and who handles it; its steps are copied from the setting
 * privacy.breach_steps as it read then. Never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->timestamp('found_at')->useCurrent();
            $table->json('categories');
            $table->string('summary', 500);
            $table->foreignId('handled_by')->nullable()->constrained('users');
            $table->string('status', 10)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
        Schema::create('incident_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained();
            $table->unsignedTinyInteger('position');
            $table->string('label', 300);
            $table->date('done_on')->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['incident_id', 'position'], 'incident_steps_position_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_steps');
        Schema::dropIfExists('incidents');
    }
};
