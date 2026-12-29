<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L243.1: the audit log is read per conference with an action prefix or a category, and its filter
 * menu lists the distinct actions of the conference. Without an index both read every row of the
 * conference, and the log is never deleted (D55). Index only: no row changes. The `conference_id`
 * foreign key keeps the baseline `(conference_id, created_at)` index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['conference_id', 'action'], 'audit_logs_conference_action_index');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_conference_action_index');
        });
    }
};
