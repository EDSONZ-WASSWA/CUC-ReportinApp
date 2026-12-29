<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (L276.6): every owner alert sent, its kind, who received it and when; never the
 * email's content. Also read to send an alert at most once an hour or a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_alerts_sent', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);
            $table->string('level', 20);
            $table->timestamp('sent_at')->useCurrent();
            $table->timestamps();
            $table->index(['kind', 'sent_at'], 'owner_alerts_sent_kind_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_alerts_sent');
    }
};
