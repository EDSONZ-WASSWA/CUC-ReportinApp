<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Exceptions\BackupFailed;
use App\Models\Backup;
use App\Models\BackupRestoreTest;
use App\Models\User;
use App\Notifications\SystemAlertNotification;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\Security\BackupCipher;
use App\Support\Security\EncryptedBackupWriter;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Database backups (L242, G1). The dump (mysqldump when it is on PATH, else the PHP dumper:
 * iFastNet shared hosting has no shell tools) is gzipped and encrypted on the fly to the system
 * owners' public key, so only ciphertext is ever written (EncryptedBackupWriter). Each run is a
 * `backups` row with its state, times, error code, the sha256 of the file and of the gzip inside,
 * and a manifest of rows per table. A failed run alerts the IT admins and the system owners.
 * Restore is manual and needs the owners' secret key: see docs/backup-restore.md.
 */
final class BackupService
{
    private const CHUNK = 500;

    /** No success in this many hours: the backups are overdue (`summary.overdue`, `backup:remind`). */
    public const OVERDUE_HOURS = 26;

    /** No passed restore test in this many days: one is due (L242.5). */
    public const RESTORE_TEST_DAYS = 90;

    /** Failed runs' rows are kept this many days. */
    public const FAILED_KEEP_DAYS = 90;

    /** A row still `running` after this many hours belongs to a run that died. */
    private const STALE_RUNNING_HOURS = 6;

    public const ERROR_CODES = ['backup_key_missing', 'encryption_unavailable', 'dump_failed', 'disk_full'];

    /**
     * One run. Answers the row, `succeeded` or `failed`; `409 backup_running` while another run
     * holds the lock. Audited `backup.run {trigger, status, error_code}`, by the person or by none.
     */
    public static function run(?User $actor = null, string $trigger = 'manual'): Backup
    {
        $lock = Cache::lock('backups:run', self::STALE_RUNNING_HOURS * 3600);
        if (! $lock->get()) {
            throw AppException::conflict('backup_running');
        }
        try {
            self::closeStaleRuns();
            $started = CarbonImmutable::now();
            $backup = Backup::query()->create([
                'conference_id' => $actor?->conference_id,
                'status' => Backup::RUNNING,
                'kind' => $trigger,
                'size' => 0,
                'created_by' => $actor?->id,
                'started_at' => $started,
            ]);
            try {
                self::perform($backup, $started);
            } catch (BackupFailed $e) {
                self::fail($backup, $started, $e->errorCode);
            } catch (Throwable $e) {
                // L283.4: the exception itself, which the log's mask writes as its class, codes and
                // masked message (a database error's SQL with placeholders, never its bound values).
                Log::error('Backup run failed', ['backup_id' => $backup->id, 'exception' => $e]);
                self::fail($backup, $started, 'dump_failed');
            }
            AuditLogger::record('backup.run', $actor?->conference_id ?? Settings::instance()->homeConferenceId(), $actor?->id, 'backup', $backup->id, [
                'trigger' => $trigger, 'status' => $backup->status, 'error_code' => $backup->error_code,
            ]);
            if ($backup->status === Backup::SUCCEEDED) {
                self::enforceRetention();
            }

            return $backup;
        } finally {
            $lock->release();
        }
    }

    /** Absolute path of an encrypted backup's file. */
    public static function absolutePath(Backup $backup): string
    {
        return rtrim((string) config('backup.directory'), '/\\').DIRECTORY_SEPARATOR.basename((string) $backup->file_name);
    }

    /**
     * The key every backup's own key is sealed to: BACKUP_PUBLIC_KEY. Only on a developer's machine
     * or in the tests (APP_ENV local or testing, L265.4), the development key pair kept in storage
     * when none is set; anywhere else (production, staging) the run is refused.
     */
    public static function publicKey(): string
    {
        $configured = config('backup.public_key');
        if (is_string($configured) && trim($configured) !== '') {
            return BackupCipher::publicKey($configured)
                ?? throw new BackupFailed('backup_key_missing', 'BACKUP_PUBLIC_KEY is not a valid public key.');
        }
        if (! app()->environment(['local', 'testing'])) {
            throw new BackupFailed('backup_key_missing', 'BACKUP_PUBLIC_KEY is not set.');
        }

        return sodium_crypto_box_publickey(self::developmentKeypair());
    }

    /**
     * Local runs only (never production): a key pair made once and kept in storage, so a developer
     * can open their own backups with `backup:decrypt --secret-key-file=storage/app/backup-dev-keypair.txt`.
     */
    private static function developmentKeypair(): string
    {
        $file = storage_path('app/backup-dev-keypair.txt');
        if (is_file($file)) {
            return BackupCipher::keypairFromSecret((string) file_get_contents($file));
        }
        $pair = sodium_crypto_box_keypair();
        file_put_contents($file, base64_encode($pair)."\n");
        @chmod($file, 0600);

        return $pair;
    }

    /**
     * The figures `GET /backups` shows: the last success and failure, whether backups are overdue
     * and whether a restore test is due.
     *
     * @return array<string, mixed>
     */
    public static function summary(): array
    {
        $lastSuccess = Backup::query()->where('status', Backup::SUCCEEDED)->max('finished_at');
        $lastFailure = Backup::query()->where('status', Backup::FAILED)->max('finished_at');
        $lastTest = BackupRestoreTest::query()->orderByDesc('tested_on')->orderByDesc('id')->first();
        $lastPassed = BackupRestoreTest::query()->where('result', 'passed')->max('tested_on');
        $today = ConferenceClock::today();

        return [
            'last_success_at' => $lastSuccess === null ? null : CarbonImmutable::parse($lastSuccess)->toIso8601String(),
            'last_failure_at' => $lastFailure === null ? null : CarbonImmutable::parse($lastFailure)->toIso8601String(),
            'overdue' => self::overdue(),
            'restore_test_due' => $lastPassed === null
                || CarbonImmutable::parse($lastPassed)->toDateString() < CarbonImmutable::parse($today)->subDays(self::RESTORE_TEST_DAYS)->toDateString(),
            'last_restore_test' => $lastTest ? self::restoreTestBrief($lastTest) : null,
        ];
    }

    public static function overdue(): bool
    {
        $hours = self::hoursSinceLastSuccess();

        return $hours === null || $hours >= self::OVERDUE_HOURS;
    }

    /** Hours since the newest successful backup, or null when none has succeeded. */
    public static function hoursSinceLastSuccess(): ?float
    {
        $last = Backup::query()->where('status', Backup::SUCCEEDED)->max('finished_at');

        return $last === null ? null : abs(now()->floatDiffInHours(CarbonImmutable::parse($last)));
    }

    /** @return array{id: int, tested_on: ?string, result: string} */
    public static function restoreTestBrief(BackupRestoreTest $test): array
    {
        return ['id' => $test->id, 'tested_on' => $test->tested_on?->toDateString(), 'result' => $test->result];
    }

    /**
     * A real generated column (MySQL "STORED GENERATED"/"VIRTUAL GENERATED", MariaDB "PERSISTENT
     * GENERATED"), not a column whose default is an expression ("DEFAULT_GENERATED"), which holds
     * ordinary data and must be dumped.
     */
    public static function isGeneratedColumn(string $extra): bool
    {
        return preg_match('/\b(STORED|VIRTUAL|PERSISTENT) GENERATED\b/i', $extra) === 1;
    }

    private static function perform(Backup $backup, CarbonImmutable $started): void
    {
        if (! BackupCipher::available()) {
            throw new BackupFailed('encryption_unavailable', 'ext-sodium is not available.');
        }
        $public = self::publicKey();
        $dir = rtrim((string) config('backup.directory'), '/\\');
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new BackupFailed('dump_failed', 'The backup directory cannot be created.');
        }

        // File name prefix: setting backups.file_prefix (D80); the time is UTC.
        $prefix = (string) Settings::instance()->get('backups.file_prefix', Settings::instance()->homeConferenceId());
        $name = $prefix.$started->utc()->format('Ymd-His').'.sql.gz.enc';
        for ($n = 2; is_file($dir.DIRECTORY_SEPARATOR.$name); $n++) {
            $name = $prefix.$started->utc()->format('Ymd-His')."-{$n}.sql.gz.enc";
        }
        $path = $dir.DIRECTORY_SEPARATOR.$name;

        $counts = self::tableCounts();
        $writer = new EncryptedBackupWriter($path, $public);
        try {
            $dumped = false;
            $mysqldump = self::mysqldumpPath();
            if ($mysqldump !== null) {
                $dumped = self::dumpWithMysqldump($mysqldump, $writer, $dir);
                if (! $dumped) {
                    Log::warning('mysqldump failed — falling back to the PHP dumper');
                    $writer->abandon();
                    $writer = new EncryptedBackupWriter($path, $public);
                }
            }
            if (! $dumped) {
                self::dumpWithPhp($writer, $counts);
            }
            $file = $writer->finish();
        } catch (Throwable $e) {
            $writer->abandon();
            throw $e;
        }

        $finished = CarbonImmutable::now();
        $backup->update([
            'status' => Backup::SUCCEEDED,
            'path' => $name,
            'file_name' => $name,
            'size' => $file['size'],
            'encrypted' => true,
            'sha256' => $file['sha256'],
            'plain_sha256' => $file['plain_sha256'],
            'manifest' => ['tables' => count($counts), 'rows' => array_sum($counts), 'by_table' => $counts],
            'finished_at' => $finished,
            'duration_ms' => (int) max(0, $started->diffInMilliseconds($finished)),
        ]);
    }

    private static function fail(Backup $backup, CarbonImmutable $started, string $code): void
    {
        $finished = CarbonImmutable::now();
        $backup->update([
            'status' => Backup::FAILED, 'error_code' => $code, 'finished_at' => $finished,
            'duration_ms' => (int) max(0, $started->diffInMilliseconds($finished)),
        ]);
        self::alert($backup);
    }

    /**
     * L242.3: a failed run tells every IT admin in the app (`backup_failed`) and by email, and emails
     * the system owners (OWNER_ALERT_EMAILS, else their own accounts, L264.1; the IT admins have
     * their email already). Only the error code, never a figure.
     */
    private static function alert(Backup $backup): void
    {
        $replace = ['error' => (string) $backup->error_code];
        $admins = self::itAdmins();
        foreach ($admins->groupBy('conference_id') as $conferenceId => $group) {
            NotificationService::notify($group, (int) $conferenceId, 'backup_failed', $replace, ['backup_id' => $backup->id]);
        }
        foreach ($admins as $admin) {
            if (filled($admin->email)) {
                $admin->notify(new SystemAlertNotification('backup_failed', $replace));
            }
        }
        OwnerAlerts::send(new SystemAlertNotification('backup_failed', $replace), null);
    }

    /** @return Collection<int, User> approved IT admins of every conference (the spatie team join sidesteps the request's team) */
    public static function itAdmins(): Collection
    {
        return User::query()
            ->where('users.status', 'approved')
            ->whereIn('users.id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->where('roles.name', Access::IT_ADMIN)
                ->select('model_has_roles.model_id'))
            ->get();
    }

    /** A row left `running` by a run that died is closed as failed (the lock has expired since). */
    private static function closeStaleRuns(): void
    {
        Backup::query()->where('status', Backup::RUNNING)
            ->where('started_at', '<', now()->subHours(self::STALE_RUNNING_HOURS))
            ->update(['status' => Backup::FAILED, 'error_code' => 'dump_failed', 'finished_at' => now()]);
    }

    /** @return array<string, int> table => rows */
    private static function tableCounts(): array
    {
        $tablesColumn = 'Tables_in_'.DB::getDatabaseName();
        $counts = [];
        foreach (DB::select('SHOW FULL TABLES') as $row) {
            if (($row->Table_type ?? 'BASE TABLE') !== 'BASE TABLE') {
                continue;
            }
            $table = $row->$tablesColumn;
            $counts[$table] = (int) DB::table($table)->count();
        }

        return $counts;
    }

    private static function mysqldumpPath(): ?string
    {
        $override = config('backup.mysqldump');
        if (is_string($override) && $override !== '') {
            return is_file($override) ? $override : null;
        }
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where mysqldump 2>NUL' : 'command -v mysqldump 2>/dev/null';
        $out = @shell_exec($cmd);
        $path = $out ? trim(explode("\n", $out)[0]) : '';

        return $path !== '' && is_file($path) ? $path : null;
    }

    /**
     * A value of a MySQL options file, quoted: a password with `#`, a quote, a backslash or spaces is
     * read as written (the client undoes these escapes inside quotes).
     */
    private static function optionValue(#[\SensitiveParameter] string $value): string
    {
        return '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']).'"';
    }

    /**
     * mysqldump's output is read from its pipe straight into the writer, so no plaintext file is
     * made. The password goes through a 0600 --defaults-extra-file, never the command line (it
     * would show in the process list on shared hosting), and no shell runs the command. Returns
     * false on any failure, so the caller starts again with the PHP dumper.
     */
    private static function dumpWithMysqldump(string $bin, EncryptedBackupWriter $writer, string $dir): bool
    {
        $db = config('database.connections.'.config('database.default'));
        $cnf = $dir.DIRECTORY_SEPARATOR.'.dump-'.bin2hex(random_bytes(8)).'.cnf';
        try {
            // L265.4: the options file is made private (owner only) before the password is written.
            $mask = umask(0077);
            try {
                $handle = @fopen($cnf, 'x');
            } finally {
                umask($mask);
            }
            if ($handle === false) {
                return false;
            }
            @chmod($cnf, 0600);
            fwrite($handle, "[client]\nuser=".self::optionValue((string) ($db['username'] ?? 'root'))."\npassword=".self::optionValue((string) ($db['password'] ?? ''))."\n");
            fclose($handle);
            $command = [
                $bin, '--defaults-extra-file='.$cnf, '--host='.($db['host'] ?? '127.0.0.1'), '--port='.(int) ($db['port'] ?? 3306),
                '--single-transaction', '--quick', '--default-character-set=utf8mb4', (string) $db['database'],
            ];
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes);
            if (! is_resource($process)) {
                return false;
            }
            $bytes = 0;
            while (! feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk !== '') {
                    $writer->write($chunk);
                    $bytes += strlen($chunk);
                }
            }
            fclose($pipes[1]);

            return proc_close($process) === 0 && $bytes > 0;
        } catch (BackupFailed $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($cnf);
        }
    }

    /**
     * Pure-PHP dumper: SHOW CREATE TABLE + chunked SELECTs → INSERT statements, streamed into the
     * writer so memory stays flat on big tables.
     *
     * @param  array<string, int>  $counts
     */
    private static function dumpWithPhp(EncryptedBackupWriter $writer, array $counts): void
    {
        $pdo = DB::connection()->getPdo();
        // One comment line: the app name is the IT admin's text, so no control character may end it.
        $appName = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) Settings::instance()->get('org.app_name', Settings::instance()->homeConferenceId()));
        $writer->write('-- '.$appName.' backup — '.now()->toIso8601String()." (php dumper)\n");
        $writer->write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($counts as $table => $count) {
            $create = DB::select("SHOW CREATE TABLE `{$table}`")[0]->{'Create Table'};
            $writer->write("DROP TABLE IF EXISTS `{$table}`;\n{$create};\n\n");

            // Generated columns are computed by the server and refuse explicit values on restore
            // (alive_key, subject_key, ...): name the stored columns and leave those out.
            $columns = collect(DB::select(
                'SELECT COLUMN_NAME AS name, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                [DB::getDatabaseName(), $table],
            ))->reject(fn ($c) => self::isGeneratedColumn((string) $c->extra))->pluck('name')->all();
            if ($columns === []) {
                $writer->write("\n");

                continue;
            }
            $columnList = implode(',', array_map(fn ($c) => "`{$c}`", $columns));
            // A stable order (the primary key, else every column) so offset paging never skips or repeats rows.
            $order = collect(DB::select("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'"))->sortBy('Seq_in_index')->pluck('Column_name')->all() ?: $columns;

            for ($offset = 0; $offset < $count; $offset += self::CHUNK) {
                $query = DB::table($table)->select($columns);
                foreach ($order as $column) {
                    $query->orderBy($column);
                }
                $sql = '';
                foreach ($query->offset($offset)->limit(self::CHUNK)->get() as $r) {
                    $values = implode(',', array_map(
                        fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $pdo->quote((string) $v)),
                        array_values((array) $r),
                    ));
                    $sql .= "INSERT INTO `{$table}` ({$columnList}) VALUES ({$values});\n";
                }
                $writer->write($sql);
            }
            $writer->write("\n");
        }

        $writer->write("SET FOREIGN_KEY_CHECKS=1;\n");
    }

    /**
     * L242.4: keep the newest `backups.keep_daily` encrypted successes, plus the newest of each of
     * the last `backups.keep_monthly` months (conference time); failed rows go after 90 days. A
     * removed backup's file is deleted and its row soft-deleted; audited `backup.retention_delete`.
     * Plaintext backups made before phase 9 are never touched by code (L256.12).
     */
    private static function enforceRetention(): void
    {
        $settings = Settings::instance();
        $home = $settings->homeConferenceId();
        $keepDaily = max(1, (int) $settings->get('backups.keep_daily', $home));
        $keepMonthly = max(0, (int) $settings->get('backups.keep_monthly', $home));
        $tz = ConferenceClock::scheduleTimezone();

        $succeeded = Backup::query()->where('status', Backup::SUCCEEDED)->where('encrypted', true)
            ->orderByDesc('started_at')->orderByDesc('id')->get();
        $keep = $succeeded->take($keepDaily)->pluck('id')->flip();
        if ($keepMonthly > 0) {
            $from = CarbonImmutable::now($tz)->startOfMonth()->subMonths($keepMonthly - 1)->format('Y-m');
            $months = [];
            foreach ($succeeded as $backup) {
                $month = CarbonImmutable::parse($backup->started_at ?? $backup->created_at)->setTimezone($tz)->format('Y-m');
                if ($month >= $from && ! isset($months[$month])) {
                    $months[$month] = true;
                    $keep[$backup->id] = true;
                }
            }
        }
        $remove = $succeeded->reject(fn (Backup $b) => isset($keep[$b->id]));
        $remove = $remove->merge(Backup::query()->where('status', Backup::FAILED)
            ->where('created_at', '<', now()->subDays(self::FAILED_KEEP_DAYS))->get());
        if ($remove->isEmpty()) {
            return;
        }
        foreach ($remove as $old) {
            if ($old->encrypted && filled($old->file_name)) {
                @unlink(self::absolutePath($old));
            }
            $old->delete();
        }
        AuditLogger::record('backup.retention_delete', $home, null, 'backup', null, ['ids' => $remove->pluck('id')->values()->all()]);
    }
}
