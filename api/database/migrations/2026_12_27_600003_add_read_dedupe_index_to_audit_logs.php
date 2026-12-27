<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L193, L196: the autosave asks whether the same user already has a `giving.view` entry for the
 * same report in the last 30 minutes (`user_id`, `action`, `subject_type`, `subject_id`, then
 * `created_at >= ?`). Without an index that scans every audit row of the user, and the audit log
 * is never deleted (D55). Index only: no row changes. The `user_id` foreign key then uses this
 * index (InnoDB drops the one it made for the key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['user_id', 'action', 'subject_type', 'subject_id', 'created_at'], 'audit_logs_read_dedupe_index');
        });
    }

    public function down(): void
    {
        // InnoDB lets the `user_id` foreign key use this index and drops the one it made itself, so
        // the key gets a plain index back before this one goes (else the drop is refused).
        $ownIndex = Schema::hasIndex('audit_logs', ['user_id']);
        Schema::table('audit_logs', function (Blueprint $table) use ($ownIndex) {
            if (! $ownIndex) {
                $table->index('user_id', 'audit_logs_user_id_foreign');
            }
            $table->dropIndex('audit_logs_read_dedupe_index');
        });
    }
};
