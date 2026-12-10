<?php

use App\Models\Backup;
use Illuminate\Support\Facades\DB;

/**
 * The PHP dumper's output must actually restore: gunzip it, create a scratch
 * database, import statement-by-statement over PDO, compare row counts, drop it.
 */
it('produces a dump that restores into a scratch database', function () {
    $admin = $this->makeUser('conference_admin');

    // POST /backups runs the dumper synchronously.
    $created = $this->post('/api/v1/backups', [], $this->tokenHeaders($admin));
    $created->assertCreated();
    $file = storage_path('app/'.$created->json('backup.path'));
    expect(is_file($file))->toBeTrue();

    $sql = gzdecode(file_get_contents($file));
    expect($sql)->toContain('CREATE TABLE')->toContain('INSERT INTO');

    $expected = [];
    foreach (['districts', 'zones', 'forms', 'churches'] as $table) {
        $expected[$table] = DB::table($table)->count();
    }

    $pdo = DB::connection()->getPdo();
    $cfg = config('database.connections.'.config('database.default'));
    $scratch = 'cuc_v3_restore_test';
    $pdo->exec("DROP DATABASE IF EXISTS `{$scratch}`");
    $pdo->exec("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $restore = new \PDO(
            "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$scratch};charset=utf8mb4",
            $cfg['username'], $cfg['password'],
        );
        // Split on ";\n" — the dumper emits one statement per line.
        foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || str_starts_with($stmt, '--')) {
                continue;
            }
            $restore->exec($stmt);
        }
        foreach ($expected as $table => $count) {
            $restored = (int) $restore->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            expect($restored)->toBe($count, "row count mismatch on {$table}");
        }
    } finally {
        $pdo->exec("DROP DATABASE IF EXISTS `{$scratch}`");
    }
});

it('lists backups and downloads the gzip for backups.manage holders only', function () {
    $admin = $this->makeUser('conference_admin');
    Backup::create(['conference_id' => $admin->conference_id, 'path' => 'backups/manual.sql.gz', 'size' => 10]);

    $this->get('/api/v1/backups', $this->tokenHeaders($admin))->assertOk()->assertJsonCount(1, 'data');
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $this->get('/api/v1/backups', $this->tokenHeaders($pastor))->assertForbidden();
});

it('falls back to the PHP dumper when the configured mysqldump fails', function () {
    \Illuminate\Support\Facades\Log::spy();
    config(['backup.mysqldump' => PHP_BINARY]); // exists but is not mysqldump → exec fails

    $backup = \App\Services\BackupService::run();
    $sql = gzdecode(file_get_contents(storage_path('app/'.$backup->path)));
    expect($sql)->toContain('CREATE TABLE')->toContain('php dumper');
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with(\Mockery::pattern('/mysqldump/i'));
});

it('reminds admins when the latest backup is stale, once per day', function () {
    $admin = $this->makeUser('conference_admin');
    $old = Backup::create(['conference_id' => $admin->conference_id, 'path' => 'backups/old.sql.gz', 'size' => 1]);
    $old->created_at = now()->subDays(10);
    $old->save();

    $this->artisan('backup:remind')->assertSuccessful();
    expect(\App\Models\AppNotification::query()->where('user_id', $admin->id)->where('type', 'backup_reminder')->count())->toBeGreaterThan(0);
    $count = \App\Models\AppNotification::query()->where('type', 'backup_reminder')->count();
    $this->artisan('backup:remind')->assertSuccessful(); // second run same day — deduped
    expect(\App\Models\AppNotification::query()->where('type', 'backup_reminder')->count())->toBe($count);
});
