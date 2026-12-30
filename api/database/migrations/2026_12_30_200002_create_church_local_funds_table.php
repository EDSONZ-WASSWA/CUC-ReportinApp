<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11 (L304.2, P49): the cash book's blank columns are a church's own local funds, named by the
 * treasurer and approved by the district pastor or an associate. A slot is the `local_<slot>` column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('church_local_funds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained();
            $table->foreignId('church_id')->constrained('churches');
            $table->unsignedTinyInteger('slot');
            $table->string('label', 60);
            $table->string('status', 12)->default('pending');
            $table->foreignId('proposed_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['church_id', 'slot', 'status'], 'church_local_funds_slot_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('church_local_funds');
    }
};
