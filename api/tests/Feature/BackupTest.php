<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupRestoreTest;
use App\Models\User;
use App\Notifications\SystemAlertNotification;
use App\Services\BackupService;
use App\Support\ConferenceClock;
use App\Support\Security\BackupCipher;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/*
 * Backups (L242, G1): encrypted to the system owners' key, daily, with status, checksums, a
 * manifest, alerts, retention and restore tests. The suite's backups are sealed to the test run's
 * key pair and written under storage/framework/testing/backups (TestCase), never the real folder.
 */

function p9bH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** A succeeded encrypted row with a file of its own, started at $at, for the retention tests. */
function p9bFake(string $at, string $status = Backup::SUCCEEDED, bool $encrypted = true): Backup
{
    $name = 'p9b-'.bin2hex(random_bytes(4)).'.sql.gz.enc';
    $backup = Backup::query()->create([
        'status' => $status, 'kind' => 'schedule', 'path' => $name, 'file_name' => $name, 'size' => 3,
        'encrypted' => $encrypted, 'started_at' => $at, 'finished_at' => $at,
    ]);
    $backup->forceFill(['created_at' => $at])->save();
    if ($status === Backup::SUCCEEDED && $encrypted) {
        $dir = config('backup.directory');
        is_dir($dir) || mkdir($dir, 0755, true);
        file_put_contents(BackupService::absolutePath($backup), 'enc');
    }

    return $backup;
}

it('produces an encrypted dump that decrypts with the owners\' key and restores into a scratch database', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');

    $created = $this->postJson('/api/v1/backups', [], p9bH($admin))->assertCreated();
    expect($created->json('backup.status'))->toBe('succeeded')
        ->and($created->json('backup.encrypted'))->toBeTrue()
        ->and($created->json('backup.trigger'))->toBe('manual')
        ->and($created->json('backup.file_name'))->toEndWith('.sql.gz.enc')
        ->and($created->json('backup'))->not->toHaveKey('path')
        ->and($created->json('backup.manifest.tables'))->toBeGreaterThan(40)
        ->and($created->json('backup.created_by.id'))->toBe($admin->id);
    $backup = Backup::query()->findOrFail($created->json('backup.id'));
    $file = BackupService::absolutePath($backup);
    expect(hash_file('sha256', $file))->toBe($created->json('backup.sha256'))
        ->and(substr((string) file_get_contents($file), 0, 7))->toBe(BackupCipher::MAGIC);

    $expected = [];
    foreach (['districts', 'zones', 'forms', 'churches'] as $table) {
        $expected[$table] = DB::table($table)->count();
        expect($backup->manifest['by_table'][$table])->toBe($expected[$table]);
    }
    $sql = backupSql($backup);
    expect($sql)->toContain('CREATE TABLE')->toContain('INSERT INTO');

    // On a connection of its own (withScratchDatabase): the test's transaction stays open, so the
    // next test does not rebuild the database.
    withScratchDatabase('cuc_v3_restore_test', function (PDO $restore) use ($sql, $expected) {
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
    });
    expect(DB::connection()->getPdo()->inTransaction())->toBeTrue();
    $audit = AuditLog::query()->where('action', 'backup.run')->where('subject_id', (string) $backup->id)->firstOrFail();
    expect($audit->meta)->toBe(['trigger' => 'manual', 'status' => 'succeeded', 'error_code' => null]);
});

it('holds no readable member name or amount: only the owners\' secret key opens them (L244, G1)', function () {
    /** @var TestCase $this */
    sentinelReport($this->district('Makerere'));

    $backup = BackupService::run(null, 'schedule');
    expect($backup->status)->toBe('succeeded');
    $raw = (string) file_get_contents(BackupService::absolutePath($backup));
    expect($raw)->not->toContain(SENTINEL_MEMBER)
        ->and($raw)->not->toContain((string) SENTINEL_AMOUNT)
        ->and($raw)->not->toContain('INSERT INTO')
        ->and(@gzdecode($raw))->toBeFalse();

    // A wrong key opens nothing; the right one gives the dump back, sentinels and all.
    $out = BackupService::absolutePath($backup).'.wrong.gz';
    expect(fn () => BackupCipher::decrypt(BackupService::absolutePath($backup), $out, sodium_crypto_box_keypair()))
        ->toThrow(RuntimeException::class, 'does not open');
    expect(is_file($out))->toBeFalse();
    $sql = backupSql($backup);
    expect($sql)->toContain(SENTINEL_MEMBER)->toContain((string) SENTINEL_AMOUNT);
});

it('detects a changed or cut file', function () {
    $backup = BackupService::run();
    $file = BackupService::absolutePath($backup);
    $bytes = (string) file_get_contents($file);
    try {
        file_put_contents($file, substr($bytes, 0, -40));
        expect(fn () => BackupCipher::decrypt($file, $file.'.cut.gz', TestCase::backupKeypair()))->toThrow(RuntimeException::class);
        $flipped = $bytes;
        $flipped[200] = chr(ord($flipped[200]) ^ 1);
        file_put_contents($file, $flipped);
        expect(fn () => BackupCipher::decrypt($file, $file.'.flip.gz', TestCase::backupKeypair()))->toThrow(RuntimeException::class);
        expect(is_file($file.'.cut.gz'))->toBeFalse()->and(is_file($file.'.flip.gz'))->toBeFalse();
    } finally {
        @unlink($file);
    }
});

it('lists backups with a summary, shows one and streams the ciphertext to backups.manage holders only', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $backup = BackupService::run($admin);
    try {
        $list = $this->getJson('/api/v1/backups', p9bH($admin))->assertOk();
        expect($list->json('data.0.id'))->toBe($backup->id)
            ->and($list->json('data.0'))->toHaveKeys(['status', 'trigger', 'file_name', 'started_at', 'finished_at', 'duration_ms', 'size', 'sha256',
                'encrypted', 'error_code', 'manifest', 'created_by', 'downloaded_at', 'last_restore_test'])
            ->and($list->json('summary.overdue'))->toBeFalse()
            ->and($list->json('summary.restore_test_due'))->toBeTrue()
            ->and($list->json('summary.last_restore_test'))->toBeNull();

        $one = $this->getJson("/api/v1/backups/{$backup->id}", p9bH($admin))->assertOk();
        expect($one->json('backup.manifest.by_table.forms'))->toBe(DB::table('forms')->count())
            ->and($one->json('backup.plain_sha256'))->toBe($backup->plain_sha256)
            ->and($one->json('backup.restore_tests'))->toBe([]);

        $download = $this->get("/api/v1/backups/{$backup->id}/download", p9bH($admin))->assertOk();
        expect($download->headers->get('Content-Type'))->toContain('application/octet-stream')
            ->and((string) $download->headers->get('Cache-Control'))->toContain('no-store')
            ->and(hash('sha256', $download->streamedContent()))->toBe($backup->sha256)
            ->and($backup->fresh()->downloaded_at)->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'backup.download')->where('subject_id', (string) $backup->id)->count())->toBe(1);

        $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
        $this->getJson('/api/v1/backups', p9bH($pastor))->assertForbidden();
        $this->getJson("/api/v1/backups/{$backup->id}", p9bH($pastor))->assertForbidden();
    } finally {
        @unlink(BackupService::absolutePath($backup));
    }
});

it('never serves or removes a plaintext backup made before phase 9 (L256.12)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $old = Backup::query()->create(['path' => 'backups/old-plain.sql.gz', 'file_name' => 'old-plain.sql.gz', 'size' => 10,
        'status' => 'succeeded', 'kind' => 'manual', 'encrypted' => false, 'started_at' => now()->subMonths(30), 'finished_at' => now()->subMonths(30)]);

    $this->get("/api/v1/backups/{$old->id}/download", p9bH($admin))->assertStatus(409)->assertJsonPath('error.code', 'backup_not_encrypted');

    // A run and its retention sweep leave the old row alone.
    $new = BackupService::run();
    @unlink(BackupService::absolutePath($new));
    expect(Backup::query()->find($old->id))->not->toBeNull();
});

it('falls back to the PHP dumper when the configured mysqldump fails', function () {
    Log::spy();
    config(['backup.mysqldump' => PHP_BINARY]); // exists but is not mysqldump → exec fails

    $backup = BackupService::run();
    // The dump of the test database is read here only; its file is removed at once.
    $sql = backupSql($backup);
    expect(is_file(BackupService::absolutePath($backup)))->toBeFalse();
    expect($sql)->toContain('CREATE TABLE')->toContain('php dumper');
    Log::shouldHaveReceived('warning')->with(Mockery::pattern('/mysqldump/i'));
});

it('refuses to write a plaintext backup in production without the key, records the failure and alerts (L242.2, L242.3)', function () {
    /** @var TestCase $this */
    Notification::fake();
    $admin = $this->makeUser('it_admin');
    config(['backup.public_key' => null, 'backup.owner_alert_emails' => 'owner.one@example.org, not-an-address, owner.two@example.org']);
    $files = count(glob(config('backup.directory').'/*') ?: []);
    app()->detectEnvironment(fn () => 'production');
    try {
        $answer = $this->postJson('/api/v1/backups', [], p9bH($admin))->assertStatus(503)->assertJsonPath('error.code', 'backup_key_missing');
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    $row = Backup::query()->findOrFail($answer->json('error.details.backup_id'));
    expect($row->status)->toBe('failed')
        ->and($row->error_code)->toBe('backup_key_missing')
        ->and($row->file_name)->toBeNull()
        ->and(count(glob(config('backup.directory').'/*') ?: []))->toBe($files);

    expect(AppNotification::withoutGlobalScope('conference')->where('user_id', $admin->id)->where('type', 'backup_failed')->first()?->data)
        ->toBe(['backup_id' => $row->id]);
    Notification::assertSentTo($admin, SystemAlertNotification::class, fn ($n) => $n->type === 'backup_failed' && $n->replace === ['error' => 'backup_key_missing']);
    Notification::assertSentOnDemand(SystemAlertNotification::class,
        fn ($n, array $channels, AnonymousNotifiable $to) => $to->routes['mail'] === ['owner.one@example.org', 'owner.two@example.org']);
    $audit = AuditLog::query()->where('action', 'backup.run')->where('subject_id', (string) $row->id)->firstOrFail();
    expect($audit->meta)->toBe(['trigger' => 'manual', 'status' => 'failed', 'error_code' => 'backup_key_missing']);
});

it('fails with encryption_unavailable without sodium, and a scheduled failure is audited with no person', function () {
    /** @var TestCase $this */
    Notification::fake();
    BackupCipher::$availableOverride = false;
    try {
        $code = Artisan::call('backup:run');
    } finally {
        BackupCipher::$availableOverride = null;
    }
    expect($code)->toBe(1);
    $row = Backup::query()->latest('id')->firstOrFail();
    expect($row->status)->toBe('failed')->and($row->error_code)->toBe('encryption_unavailable')->and($row->kind)->toBe('schedule');
    $audit = AuditLog::query()->where('action', 'backup.run')->where('subject_id', (string) $row->id)->firstOrFail();
    expect($audit->user_id)->toBeNull()->and($audit->conference_id)->toBe($this->cuc()->id)
        ->and($audit->meta['error_code'])->toBe('encryption_unavailable');

    $admin = $this->makeUser('it_admin');
    BackupCipher::$availableOverride = false;
    try {
        $this->postJson('/api/v1/backups', [], p9bH($admin))->assertStatus(503)->assertJsonPath('error.code', 'encryption_unavailable');
    } finally {
        BackupCipher::$availableOverride = null;
    }
});

it('answers 409 backup_running while another run holds the lock', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $lock = Cache::lock('backups:run', 60);
    expect($lock->get())->toBeTrue();
    try {
        $this->postJson('/api/v1/backups', [], p9bH($admin))->assertStatus(409)->assertJsonPath('error.code', 'backup_running');
    } finally {
        $lock->release();
    }
});

it('keeps the newest 14 and the newest of each of the last 12 months, and failed rows 90 days (L242.4)', function () {
    $now = now();
    $daily = collect(range(1, 16))->map(fn (int $d) => p9bFake($now->copy()->subDays($d)->toDateTimeString()));
    // One a month for the 14 months before; a second, older one in one of those months.
    $monthly = collect(range(2, 15))->map(fn (int $m) => p9bFake($now->copy()->startOfMonth()->subMonths($m)->addDays(20)->toDateTimeString()));
    $older = p9bFake($now->copy()->startOfMonth()->subMonths(3)->addDays(2)->toDateTimeString());
    $failedOld = p9bFake($now->copy()->subDays(100)->toDateTimeString(), Backup::FAILED);
    $failedNew = p9bFake($now->copy()->subDays(10)->toDateTimeString(), Backup::FAILED);

    $new = BackupService::run();
    @unlink(BackupService::absolutePath($new));

    $alive = Backup::query()->pluck('id')->flip();
    // The run itself and the 13 newest older ones make the 14 daily ones.
    expect($daily->take(13)->every(fn (Backup $b) => isset($alive[$b->id])))->toBeTrue();
    $tz = ConferenceClock::scheduleTimezone();
    $from = CarbonImmutable::now($tz)->startOfMonth()->subMonths(11)->format('Y-m');
    foreach ($monthly as $b) {
        $month = CarbonImmutable::parse($b->started_at)->setTimezone($tz)->format('Y-m');
        expect(isset($alive[$b->id]))->toBe($month >= $from, "monthly {$month}");
        if (! isset($alive[$b->id])) {
            expect(is_file(BackupService::absolutePath($b)))->toBeFalse()
                ->and(Backup::withTrashed()->find($b->id)->deleted_at)->not->toBeNull();
        }
    }
    expect(isset($alive[$older->id]))->toBeFalse()
        ->and(isset($alive[$failedOld->id]))->toBeFalse()
        ->and(isset($alive[$failedNew->id]))->toBeTrue();
    $audit = AuditLog::query()->where('action', 'backup.retention_delete')->latest('id')->firstOrFail();
    expect($audit->meta['ids'])->toContain($older->id, $failedOld->id);

    foreach (Backup::query()->get() as $b) {
        @unlink(BackupService::absolutePath($b));
    }
});

it('lets the system owners record restore tests, which the IT admin reads, and warns after 90 days (L242.5, L256.13)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $owner = $this->makeUser('system_owner');
    $backup = BackupService::run($admin);
    @unlink(BackupService::absolutePath($backup));
    $body = ['tested_on' => now()->subDays(2)->toDateString(), 'result' => 'passed', 'notes' => 'Restored on a laptop; counts match.'];

    $this->postJson("/api/v1/backups/{$backup->id}/restore-tests", $body, p9bH($admin))->assertForbidden();
    $this->postJson("/api/v1/backups/{$backup->id}/restore-tests", ['result' => 'maybe'] + $body, p9bH($owner))
        ->assertStatus(422);
    $this->postJson("/api/v1/backups/{$backup->id}/restore-tests", ['tested_on' => now()->addDays(2)->toDateString()] + $body, p9bH($owner))
        ->assertStatus(422);
    $made = $this->postJson("/api/v1/backups/{$backup->id}/restore-tests", $body, p9bH($owner))->assertCreated();
    expect($made->json('restore_test'))->toMatchArray(['backup_id' => $backup->id, 'result' => 'passed', 'by' => ['id' => $owner->id, 'name' => $owner->name]]);
    expect(AuditLog::query()->where('action', 'backup.restore_test')->first()?->meta)->toMatchArray(['result' => 'passed']);

    $list = $this->getJson('/api/v1/backups', p9bH($admin))->assertOk();
    expect($list->json('summary.restore_test_due'))->toBeFalse()
        ->and($list->json('summary.last_restore_test.result'))->toBe('passed')
        ->and($list->json('data.0.last_restore_test.id'))->toBe($made->json('restore_test.id'));
    expect($this->getJson("/api/v1/backups/{$backup->id}", p9bH($admin))->json('backup.restore_tests.0.notes'))->toBe($body['notes']);

    BackupRestoreTest::query()->update(['tested_on' => now()->subDays(91)->toDateString()]);
    expect(BackupService::summary()['restore_test_due'])->toBeTrue();
});

it('lets a system owner list, open and download backups and record a restore test, but not start a backup; the IT admin records none (L262.1)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $owner = $this->makeUser('system_owner');
    $president = $this->makeUser('president');
    $backup = p9bFake(now()->subHour()->toDateTimeString());
    try {
        $list = $this->getJson('/api/v1/backups', p9bH($owner))->assertOk();
        expect(collect($list->json('data'))->pluck('id')->all())->toContain($backup->id)
            ->and($list->json('summary.restore_test_due'))->toBeTrue();
        $this->getJson("/api/v1/backups/{$backup->id}", p9bH($owner))->assertOk()->assertJsonPath('backup.id', $backup->id);
        $download = $this->get("/api/v1/backups/{$backup->id}/download", p9bH($owner))->assertOk();
        expect($download->streamedContent())->toBe('enc')
            ->and(AuditLog::query()->where('action', 'backup.download')->where('subject_id', (string) $backup->id)->value('user_id'))->toBe($owner->id);
        // Starting a backup stays with the IT admin.
        $this->postJson('/api/v1/backups', [], p9bH($owner))->assertForbidden();
        // The console's queue shows the owners the restore test that is due.
        $this->getJson('/api/v1/admin/overview', p9bH($owner))->assertOk()->assertJsonPath('queues.backups.restore_test_due', true);

        $body = ['tested_on' => now()->subDay()->toDateString(), 'result' => 'passed', 'notes' => null];
        $this->postJson("/api/v1/backups/{$backup->id}/restore-tests", $body, p9bH($admin))->assertForbidden();
        $made = $this->postJson("/api/v1/backups/{$backup->id}/restore-tests", $body, p9bH($owner))->assertCreated();
        expect($made->json('restore_test.by.id'))->toBe($owner->id);
        $this->getJson('/api/v1/backups', p9bH($admin))->assertOk()->assertJsonPath('summary.last_restore_test.result', 'passed');
        $this->getJson('/api/v1/admin/overview', p9bH($owner))->assertOk()->assertJsonPath('queues.backups.restore_test_due', false);

        // Neither permission: nothing to read.
        $this->getJson('/api/v1/backups', p9bH($president))->assertForbidden();
        $this->getJson("/api/v1/backups/{$backup->id}", p9bH($president))->assertForbidden();
        $this->get("/api/v1/backups/{$backup->id}/download", p9bH($president))->assertForbidden();
        expect($this->getJson('/api/v1/admin/overview', p9bH($president))->assertOk()->json('queues.backups'))->toBeNull();
    } finally {
        @unlink(BackupService::absolutePath($backup));
    }
});

it('prints a key pair and decrypts a backup offline with it, checking the sha256', function () {
    expect(Artisan::call('backup:keypair'))->toBe(0);
    $out = Artisan::output();
    preg_match('/BACKUP_PUBLIC_KEY=(\S+)/', $out, $public);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $out))));
    $secret = end($lines);
    expect(BackupCipher::publicKey($public[1] ?? null))->not->toBeNull();

    config(['backup.public_key' => $public[1]]);
    $backup = BackupService::run();
    $file = BackupService::absolutePath($backup);
    $keyFile = $file.'.key';
    file_put_contents($keyFile, $secret);
    try {
        expect(Artisan::call('backup:decrypt', ['file' => $file, '--secret-key-file' => $keyFile, '--sha256' => str_repeat('0', 64)]))->toBe(1);
        expect(is_file(substr($file, 0, -4)))->toBeFalse();
        expect(Artisan::call('backup:decrypt', ['file' => $file, '--secret-key-file' => $keyFile, '--sha256' => $backup->plain_sha256]))->toBe(0);
        expect(gzdecode((string) file_get_contents(substr($file, 0, -4))))->toContain('CREATE TABLE');
    } finally {
        @unlink(substr($file, 0, -4));
        @unlink($keyFile);
        @unlink($file);
    }
});

it('reminds admins when no backup succeeded in 26 hours, once per day', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    p9bFake(now()->subHours(20)->toDateTimeString());
    $this->artisan('backup:remind')->assertSuccessful();
    expect(AppNotification::withoutGlobalScope('conference')->where('type', 'backup_reminder')->count())->toBe(0);

    Backup::query()->update(['finished_at' => now()->subHours(30)]);
    $this->artisan('backup:remind')->assertSuccessful();
    expect(AppNotification::withoutGlobalScope('conference')->where('user_id', $admin->id)->where('type', 'backup_reminder')->count())->toBe(1);
    $this->artisan('backup:remind')->assertSuccessful(); // second run same day — deduped
    expect(AppNotification::withoutGlobalScope('conference')->where('type', 'backup_reminder')->where('user_id', $admin->id)->count())->toBe(1);
    foreach (Backup::query()->get() as $b) {
        @unlink(BackupService::absolutePath($b));
    }
});
