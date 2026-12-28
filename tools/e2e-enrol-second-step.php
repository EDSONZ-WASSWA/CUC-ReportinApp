<?php

/**
 * End-to-end fixture for the second sign-in step (L238, L257.7). SCRATCH DATABASES ONLY.
 *
 * The real-API Playwright specs sign in as seeded accounts. Any account that must use the
 * second step (L238.2) gets a confirmed authenticator here, with the API suite's test secret
 * (api/tests/TestCase.php TEST_TOTP_SECRET) or E2E_TOTP_SECRET. The helper in app/e2e then
 * types a code computed from that secret.
 *
 * Usage, from the repository root, with the scratch database named in DB_DATABASE:
 *   DB_DATABASE=cuc_v3_p9shots php tools/e2e-enrol-second-step.php
 *
 * It refuses to run in production, and on any database whose name is not a scratch name:
 * cuc_v3_pNshots, cuc_v3_e2e... or cuc_v3_testing. cuc_v3 and cuc_v3_demo are never touched.
 * A secret known to everyone must never protect a real account.
 */

use App\Models\User;
use App\Services\Auth\SecondStep;
use App\Support\CurrentConference;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../api/vendor/autoload.php';
$app = require __DIR__.'/../api/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (app()->environment('production')) {
    fwrite(STDERR, "Refused: APP_ENV is production.\n");
    exit(1);
}
// DB_URL overrides the host and the database while DB_DATABASE still reads as a scratch name,
// so it is refused outright; then the name is read from the live connection, not from config.
$url = (string) (getenv('DB_URL') ?: config('database.connections.'.config('database.default').'.url') ?? '');
if ($url !== '') {
    fwrite(STDERR, "Refused: DB_URL is set. Name the scratch database with DB_DATABASE only.\n");
    exit(1);
}
$database = (string) (DB::selectOne('SELECT DATABASE() AS name')->name ?? '');
if (preg_match('/^cuc_v3_(p\d+[a-z]*shots|e2e[a-z0-9_]*|testing)$/', $database) !== 1) {
    fwrite(STDERR, "Refused: '{$database}' is not a scratch database (cuc_v3_pNshots, cuc_v3_e2e..., cuc_v3_testing).\n");
    exit(1);
}

$secret = getenv('E2E_TOTP_SECRET') ?: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
if (preg_match('/^[A-Z2-7]{16,}$/', $secret) !== 1) {
    fwrite(STDERR, "Refused: E2E_TOTP_SECRET is not upper-case Base32 of at least 16 characters.\n");
    exit(1);
}

$enrolled = 0;
$skipped = 0;
User::query()->withoutGlobalScopes()->orderBy('id')->each(function (User $user) use ($secret, &$enrolled, &$skipped): void {
    $required = app(CurrentConference::class)->within((int) $user->conference_id, fn (): bool => SecondStep::requiredFor($user));
    if (! $required) {
        $skipped++;

        return;
    }
    $user->forceFill([
        'totp_secret' => $secret, 'totp_confirmed_at' => now(), 'totp_last_step' => null,
        'totp_pending_secret' => null, 'totp_pending_until' => null, 'totp_pending_attempts' => 0,
        'recovery_codes' => null,
    ])->save();
    $enrolled++;
});

fwrite(STDOUT, "Database {$database}: {$enrolled} accounts enrolled with the e2e secret, {$skipped} left as they were.\n");
