<?php

namespace Tests;

use App\Models\Conference;
use App\Models\Department;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\OfficerAssistant;
use App\Models\Period;
use App\Models\Posting;
use App\Models\User;
use App\Services\Auth\SecondStep;
use App\Services\Auth\Sessions;
use App\Services\PeriodService;
use App\Services\ReportingRules;
use App\Services\Structure\StructureTimeline;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\CurrentConference;
use App\Support\Observability\SlowQueries;
use App\Support\Security\BackupCipher;
use App\Support\Security\Base32;
use App\Support\Security\Totp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /** With RefreshDatabase the seed runs once, after the migrations; each test then rolls back its own changes. */
    protected $seed = true;

    /**
     * The suite runs on a fixed date (D55: it must pass on any day for 20 years). Every test, and the
     * one-off seed, starts at this instant in conference time; a test that needs another date
     * travels there itself (`$this->travelTo(...)`), and `travelBack()` returns here, not to the
     * real date. Env CUC_TEST_NOW (e.g. "2027-03-15" or "2031-06-15 08:30") moves the instant to
     * prove the suite does not depend on it.
     */
    public const SUITE_NOW = '2026-11-15 10:00:00';

    /** The timezone SUITE_NOW is read in: the seeded conference's (setting calendar.timezone). */
    public const SUITE_TIMEZONE = 'Africa/Kampala';

    /** The instant every test starts at, in UTC like the app's timestamps. */
    public static function suiteNow(): CarbonImmutable
    {
        $override = Env::get('CUC_TEST_NOW');
        $at = is_string($override) && trim($override) !== '' ? trim($override) : self::SUITE_NOW;

        return CarbonImmutable::parse($at, self::SUITE_TIMEZONE)->utc();
    }

    /**
     * The authenticator secret test accounts are enrolled with (base32, 20 bytes), so a test can
     * type a code from it (totpCode()).
     */
    public const TEST_TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /**
     * L240.4: passwords the breached-password check (faked, below) reports as breached. The suite
     * never calls the real service.
     *
     * @var list<string>
     */
    protected array $breachedPasswords = [];

    /** When true, the faked breached-password service answers 503, as when it cannot be reached. */
    protected bool $breachServiceDown = false;

    /** The backup key pair of this test run (L242.1), made once per process and never written to disk. */
    private static ?string $backupKeypair = null;

    public static function backupKeypair(): string
    {
        return self::$backupKeypair ??= sodium_crypto_box_keypair();
    }

    /** Whether this process has decided on CUC_TEST_REUSE_DB already (L282). */
    private static bool $reuseDecided = false;

    /**
     * L282: `CUC_TEST_REUSE_DB=1` lets a run reuse a test database that an earlier run migrated and
     * seeded, instead of RefreshDatabase's `migrate:fresh --seed` (up to an hour on a slow disk). Off
     * by default; for iteration runs while building only (D94). The final full run of every suite,
     * and any run that proves a pull request, rebuilds from scratch.
     *
     * The database is reused only when its `migrations` table lists exactly the migration files in
     * database/migrations, the seed is there (a conference exists) and (L283.13) the fingerprint
     * the last rebuild of this database left matches the tree now: the content of every file in
     * database/migrations, database/seeders and database/forms, and SUITE_NOW. Otherwise the run
     * rebuilds as usual. A rebuild deletes the fingerprint first and writes it once the migrations
     * and the seed have run, so a rebuild that failed half-way is never reused. Each test still
     * runs in its own transaction, rolled back after it, and the seed depends only on SUITE_NOW, so
     * a reused database starts every test as a rebuilt one would.
     *
     *     CUC_TEST_REUSE_DB=1 DB_DATABASE=cuc_v3_testing timeout 1500 php artisan test --compact tests/Feature/X.php
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        // Decided once a process, by the first test that refreshes the database.
        if (self::$reuseDecided || ! in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            return;
        }
        self::$reuseDecided = true;
        $wanted = in_array(Env::get('CUC_TEST_REUSE_DB'), ['1', true], true);
        if ($wanted && $this->databaseMatchesMigrations() && $this->fingerprintMatches()) {
            RefreshDatabaseState::$migrated = true;
            fwrite(STDERR, "CUC_TEST_REUSE_DB: reusing the migrated test database.\n");

            return;
        }
        if ($wanted) {
            fwrite(STDERR, "CUC_TEST_REUSE_DB: the test database does not match the tree; rebuilding.\n");
        }
        // The rebuild runs in setUpTraits, after this; its fingerprint is written once it is done.
        $path = $this->fingerprintPath();
        @unlink($path);
        $this->afterApplicationCreated(function () use ($path) {
            if (RefreshDatabaseState::$migrated) {
                @mkdir(dirname($path), 0775, true);
                @file_put_contents($path, self::treeFingerprint());
            }
        });
    }

    /** Where the last rebuild of this test database left its fingerprint. */
    private function fingerprintPath(): string
    {
        $database = preg_replace('/[^A-Za-z0-9_]/', '_', (string) $this->app['db']->connection()->getDatabaseName());

        return storage_path('framework/testing/reuse-'.$database.'.sha256');
    }

    private function fingerprintMatches(): bool
    {
        $path = $this->fingerprintPath();

        return is_file($path) && hash_equals(self::treeFingerprint(), trim((string) file_get_contents($path)));
    }

    /** L283.13: what the seeded database is built from, by content: migrations, seeders, forms and SUITE_NOW. */
    private static function treeFingerprint(): string
    {
        $parts = [];
        foreach (['migrations', 'seeders', 'forms'] as $folder) {
            $root = database_path($folder);
            if (! is_dir($root)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $relative = $folder.'/'.str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $parts[$relative] = hash_file('sha256', $file->getPathname());
                }
            }
        }
        ksort($parts);
        $parts['suite_now'] = self::suiteNow()->toIso8601String();

        return hash('sha256', (string) json_encode($parts));
    }

    /** Does the test database hold exactly the tree's migrations, and the seed? */
    private function databaseMatchesMigrations(): bool
    {
        try {
            $db = $this->app['db']->connection();
            if (! $db->getSchemaBuilder()->hasTable('migrations') || ! $db->getSchemaBuilder()->hasTable('conferences')) {
                return false;
            }
            $ran = $db->table('migrations')->pluck('migration')->map(fn ($m) => (string) $m)->sort()->values()->all();
            $files = collect(glob(database_path('migrations/*.php')) ?: [])->map(fn ($f) => basename($f, '.php'))->sort()->values()->all();

            return $ran !== [] && $ran === $files && $db->table('conferences')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    protected function setUp(): void
    {
        // Before the application boots, so the seed (published versions, governing form shape,
        // policy rows) also runs on the suite's date.
        $this->travelTo(self::suiteNow());

        parent::setUp();

        // No test reaches the network: every outgoing request must be faked. The breached-password
        // service (L240.4) is faked here for every test; a test adds its own fakes for the rest.
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => fn (HttpRequest $request) => $this->breachServiceAnswer($request)]);

        // L242: backups made by tests are sealed to this run's key and written to a test folder, so
        // a test never adds to, reads or removes the real storage/app/backups.
        BackupCipher::$availableOverride = null;
        config([
            'backup.public_key' => base64_encode(sodium_crypto_box_publickey(self::backupKeypair())),
            'backup.directory' => storage_path('framework/testing/backups'),
            'backup.owner_alert_emails' => null,
            // The PHP dumper reads through the test's own connection, so a dump holds the test's rows;
            // mysqldump would read only what is committed. A path that is no file turns it off.
            'backup.mysqldump' => storage_path('framework/testing/no-mysqldump'),
            // Phase 10 (L268, L269): a test that turns request lines on writes them here.
            'cuc.observability.directory' => storage_path('framework/testing/observability'),
            'cuc.observability.offsets' => storage_path('framework/testing/observability/offsets.json'),
        ]);
        SlowQueries::forget();
    }

    /** The faked range answer of the breached-password service: SUFFIX:COUNT lines for the prefix. */
    private function breachServiceAnswer(HttpRequest $request): mixed
    {
        if ($this->breachServiceDown) {
            return Http::response('', 503);
        }
        $prefix = strtoupper(substr((string) parse_url($request->url(), PHP_URL_PATH), -5));
        $lines = ['0018A45C4D1DEF81644B54AB7F969B88D65:0'];
        foreach ($this->breachedPasswords as $password) {
            $hash = strtoupper(sha1($password));
            if (str_starts_with($hash, $prefix)) {
                $lines[] = substr($hash, 5).':42';
            }
        }

        return Http::response(implode("\r\n", $lines), 200);
    }

    /**
     * A day under the 2026 rules, for tests pinned with onDate(): church_monthly is still monthly
     * (its quarterly version applies from 2027-01-01, D70) and a quarterly report may be sent once
     * the months are in ("monthlies first"; from Q1 2027 only after the quarter ends).
     */
    public const BEFORE_2027 = '2026-11-15 10:00:00';

    /**
     * Pin a test to a day in conference time, as if the suite had been seeded then: travel to $at,
     * create that year's and the next year's periods if missing, date the seeded form versions no
     * later than that day and let every form follow the version that governs it. For tests that
     * assert the behaviour of a given date (the 2026 rules, the 2027 switch), so they hold whatever
     * the suite's date. Call it first, before the test makes users, churches or reports.
     */
    protected function onDate(string $at): void
    {
        $this->travelTo(CarbonImmutable::parse($at, self::SUITE_TIMEZONE)->utc());
        $conference = $this->cuc();
        $year = ConferenceClock::now($conference->id)->year;
        app(CurrentConference::class)->within($conference->id, function () use ($conference, $year) {
            $months = Period::query()->where('cycle', 'monthly')->whereIn('year', [$year, $year + 1])->count();
            if ($months < 24) {
                PeriodService::generate($conference->id);
            }
            FormVersion::query()->where('published_at', '>', now())->update(['published_at' => now()]);
            Form::query()->get()->each->syncGoverningShape();
        });
        StructureTimeline::forget();
        app()->forgetInstance(ReportingRules::class);
    }

    /** Back to the suite's fixed instant, never to the real date. */
    public function travelBack()
    {
        $this->travelTo(self::suiteNow());

        return now();
    }

    protected function cuc(): Conference
    {
        return Conference::query()->where('slug', 'cuc')->firstOrFail();
    }

    protected function district(string $name, ?string $zoneCode = null): District
    {
        return District::withoutGlobalScope('conference')
            ->where('name', $name)
            ->when($zoneCode, fn ($q) => $q->whereHas('zone', fn ($z) => $z->withoutGlobalScope('conference')->where('code', $zoneCode)))
            ->firstOrFail();
    }

    /** An approved CUC user with one role, optionally posted (active) to a district. */
    protected function makeUser(string $role, ?District $district = null, string $position = 'district_pastor', array $attributes = []): User
    {
        $conference = $this->cuc();
        $user = User::factory()->create(['conference_id' => $conference->id, ...$attributes]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($conference->id);
        $user->assignRole($role);
        $registrar->setPermissionsTeamId(null);

        if ($district) {
            app(CurrentConference::class)->within($conference->id, fn () => Posting::query()->create([
                'user_id' => $user->id, 'post_type' => Posting::TYPE_DISTRICT, 'district_id' => $district->id, 'position' => $position,
                'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
            ]));
        }
        // Officers receive reports through their office (D27, D40): post them there, like production.
        if (in_array($role, Access::OFFICERS, true)) {
            $this->postToUnit($user, $role, 'holder');
        }
        // An assistant role grants nothing without a seat (fail closed): seat them, like
        // /admin/assistants does, under a stand-in officer with the default role grant.
        if ($role === Access::OFFICER_ASSISTANT) {
            OfficerAssistant::withoutGlobalScope('conference')->create([
                'conference_id' => $conference->id, 'assistant_user_id' => $user->id,
                'officer_user_id' => User::factory()->create(['conference_id' => $conference->id])->id, 'permissions' => null,
                'confirmation' => 'confirmed',
            ]);
        }

        return $user;
    }

    /** A current unit posting (department or office) for the user. */
    public function postToUnit(User $user, string $unitKey, string $position = 'director'): Posting
    {
        $conference = $this->cuc();

        return app(CurrentConference::class)->within($conference->id, fn () => Posting::query()->create([
            'user_id' => $user->id, 'post_type' => Posting::TYPE_UNIT, 'position' => $position,
            'department_id' => Department::query()->where('key', $unitKey)->value('id'),
            'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
        ]));
    }

    /** A current zone posting for the user. */
    public function postToZone(User $user, int $zoneId): Posting
    {
        return app(CurrentConference::class)->within($this->cuc()->id, fn () => Posting::query()->create([
            'user_id' => $user->id, 'post_type' => Posting::TYPE_ZONE, 'position' => Posting::ZONE_LEADER,
            'zone_id' => $zoneId, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
        ]));
    }

    /**
     * Bearer headers for $user as after a complete sign-in: a session of the client's class (L239).
     * An account that must use the second step (L238.2) and has not set it up is first enrolled
     * with TEST_TOTP_SECRET, as if it had done so; with $enrol false it stays in the enrolment
     * state (L238.4).
     *
     * @return array<string, string>
     */
    protected function tokenHeaders(User $user, string $client = 'web', bool $enrol = true): array
    {
        if ($enrol && $user->totp_confirmed_at === null && SecondStep::requiredFor($user)) {
            $this->enrolSecondStep($user);
        }
        $issued = $user->createToken('test');
        $issued->accessToken->forceFill(['client' => $client, 'session_class' => Sessions::classFor($user, $client)])->save();

        return ['Authorization' => 'Bearer '.$issued->plainTextToken, 'Accept' => 'application/json'];
    }

    /**
     * Gives the account a confirmed authenticator with TEST_TOTP_SECRET and, when asked, these
     * recovery codes (`XXXXX-XXXXX`).
     *
     * @param  list<string>  $recoveryCodes
     */
    protected function enrolSecondStep(User $user, array $recoveryCodes = []): void
    {
        $user->forceFill([
            'totp_secret' => self::TEST_TOTP_SECRET, 'totp_confirmed_at' => now(), 'totp_last_step' => null,
            'totp_pending_secret' => null, 'totp_pending_until' => null, 'totp_pending_attempts' => 0,
            'recovery_codes' => $recoveryCodes === [] ? null
                : array_map(fn (string $c) => SecondStep::hashRecoveryCode((string) SecondStep::normaliseRecoveryCode($c)), $recoveryCodes),
        ])->save();
    }

    /**
     * A current code of $secret's authenticator (default TEST_TOTP_SECRET). The suite's clock stands
     * still, so when the account has used this step already the test moves on to the next one, as a
     * person waits for the next code.
     */
    protected function totpCode(?User $user = null, string $secret = self::TEST_TOTP_SECRET): string
    {
        $last = $user === null ? null : User::query()->whereKey($user->id)->value('totp_last_step');
        $step = Totp::step(now()->getTimestamp());
        if ($last !== null && $step <= (int) $last) {
            $this->travel(((int) $last - $step + 1) * Totp::PERIOD)->seconds();
        }

        return Totp::at(Base32::decode($secret), now()->getTimestamp());
    }

    /**
     * Signs in through the API as a person does: the password, then the second step with a TOTP
     * when the answer is a challenge. Returns the final answer's JSON (`token`, `user`).
     *
     * @param  array<string, mixed>  $extra  more of the sign-in request (client, device_id, device_name)
     * @return array<string, mixed>
     */
    protected function signIn(User $user, string $password, array $extra = []): array
    {
        $login = $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => $password, ...$extra])->assertOk();
        $challenge = $login->json('second_step.challenge');
        app('auth')->forgetGuards();
        if ($challenge === null) {
            return $login->json();
        }
        $answer = $this->postJson('/api/v1/auth/second-step', ['challenge' => $challenge, 'method' => 'totp', 'code' => $this->totpCode($user)])->assertOk();
        app('auth')->forgetGuards();

        return $answer->json();
    }
}
