<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L242 (G1): every backup is encrypted, daily and watched. `backups` gains the run's state and what
 * proves the file (status, kind of run, times, the error code, the sha256 of the file and of the
 * gzip inside, the manifest of rows per table, and whether it is encrypted); `path` may be empty, as
 * a failed run has no file. A new table keeps the system owners' restore tests (L242.5).
 *
 * Rows made before phase 9 are plaintext dumps: they keep `encrypted = 0`, are marked `succeeded`,
 * and take their file name from `path`. Nothing is deleted. Frozen SQL (no app code).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->string('path')->nullable()->change();
            $table->string('status', 12)->default('succeeded')->after('conference_id');
            $table->string('kind', 12)->default('manual')->after('status');
            $table->string('file_name')->nullable()->after('path');
            $table->boolean('encrypted')->default(false)->after('size');
            $table->char('sha256', 64)->nullable()->after('encrypted');
            $table->char('plain_sha256', 64)->nullable()->after('sha256');
            $table->string('error_code', 40)->nullable()->after('plain_sha256');
            $table->json('manifest')->nullable()->after('error_code');
            $table->timestamp('started_at')->nullable()->after('manifest');
            $table->timestamp('finished_at')->nullable()->after('started_at');
            $table->unsignedInteger('duration_ms')->nullable()->after('finished_at');
            $table->index(['status', 'started_at'], 'backups_status_started_index');
        });

        // Before phase 9 a scheduled run had no person; the file name is the last part of the path.
        DB::table('backups')->update([
            'kind' => DB::raw("CASE WHEN created_by IS NULL THEN 'schedule' ELSE 'manual' END"),
            'file_name' => DB::raw("SUBSTRING_INDEX(path, '/', -1)"),
            'started_at' => DB::raw('created_at'),
            'finished_at' => DB::raw('created_at'),
        ]);

        Schema::create('backup_restore_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->nullable()->constrained();
            $table->foreignId('backup_id')->constrained('backups');
            $table->date('tested_on');
            $table->string('result', 8);
            $table->text('notes')->nullable();
            $table->foreignId('tested_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['result', 'tested_on'], 'backup_restore_tests_result_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_restore_tests');
        Schema::table('backups', function (Blueprint $table) {
            $table->dropIndex('backups_status_started_index');
            $table->dropColumn(['status', 'kind', 'file_name', 'encrypted', 'sha256', 'plain_sha256', 'error_code', 'manifest',
                'started_at', 'finished_at', 'duration_ms']);
        });
        // `path` stays nullable: a failed run's row has none, and NOT NULL would refuse those rows.
    }
};
