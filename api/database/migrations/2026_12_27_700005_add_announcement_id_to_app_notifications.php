<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * G5 (L200): an announcement's notifications follow it. The column names the announcement a
 * notification tells about, so hide, unhide, delete and edit find its rows through an index instead
 * of every row's JSON. Frozen SQL backfill; then the notifications of announcements already hidden
 * or deleted are withdrawn, as later ones will be.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('announcement_id')->nullable()->after('type');
            // The index first, so the foreign key uses it rather than making its own.
            $table->index('announcement_id', 'app_notifications_announcement_index');
            $table->foreign('announcement_id')->references('id')->on('announcements')->nullOnDelete();
        });

        DB::statement("UPDATE app_notifications n
            JOIN announcements a ON a.id = CAST(JSON_VALUE(n.data, '$.announcement_id') AS UNSIGNED)
            SET n.announcement_id = a.id
            WHERE n.type = 'announcement' AND JSON_VALUE(n.data, '$.announcement_id') IS NOT NULL");
        DB::table('app_notifications')->whereNull('deleted_at')
            ->whereIn('announcement_id', DB::table('announcements')->select('id')
                ->where(fn ($q) => $q->whereNotNull('hidden_at')->orWhereNotNull('deleted_at')))
            ->update(['deleted_at' => now()]);
    }

    public function down(): void
    {
        DB::table('app_notifications')->whereNotNull('deleted_at')
            ->whereIn('announcement_id', DB::table('announcements')->select('id')
                ->where(fn ($q) => $q->whereNotNull('hidden_at')->orWhereNotNull('deleted_at')))
            ->update(['deleted_at' => null]);
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropForeign(['announcement_id']);
            $table->dropIndex('app_notifications_announcement_index');
            $table->dropColumn('announcement_id');
        });
    }
};
